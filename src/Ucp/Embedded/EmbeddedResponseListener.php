<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Embedded;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Error\ProtocolErrorCatalog;
use Ucp\Sdk\Error\ProtocolErrorCode;
use Ucp\Sdk\Error\RestErrorRenderer;
use Ucp\Sdk\Error\UcpProtocolException;
use Ucp\Sdk\Symfony\Bridge\SymfonyHttpBridge;

/** @internal */
#[Package('checkout')]
final class EmbeddedResponseListener
{
    public function __construct(
        private readonly UcpConfigService $configService,
        private readonly SalesChannelDomainResolver $domainResolver,
        private readonly RestErrorRenderer $errors,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->isEmbeddedRequest($request->getPathInfo())) {
            return;
        }

        $config = $this->configService->getConfig($this->domainResolver->resolveByRequest($request)?->salesChannelId);
        $origin = $request->headers->get('origin');

        // The same `404 endpoint_not_found` the SDK's EmbeddedController answers a disabled
        // transport with, but a preflight never reaches it: this listener, or else Shopware's
        // CorsListener, answers OPTIONS first. Set as a response rather than thrown, so the
        // refusal still passes through onKernelResponse() and carries the embedded headers.
        if (!$this->servesEmbeddedTransport($config)) {
            $event->setResponse($this->transportNotServed());

            return;
        }

        if ([] === $config->embeddedAllowedOrigins) {
            $event->setResponse($this->forbidden('Embedded origins are not configured for this sales channel.'));

            return;
        }

        // Without frame ancestors the CSP below is `frame-ancestors 'self'`, so no host could frame
        // the page: refuse it as plainly as a missing origin list, and EmbeddedSessionOffer offers
        // no embedded session either.
        if ([] === $config->embeddedFrameAncestors) {
            $event->setResponse($this->forbidden('Embedded frame ancestors are not configured for this sales channel.'));

            return;
        }

        // A present-but-non-allowlisted Origin is rejected. An absent Origin is not
        // a denial signal: browsers omit the header on iframe and top-level GET
        // navigations, which is exactly how the embedded surface is loaded. Framing
        // is enforced by the frame-ancestors CSP set in onKernelResponse(), cross-origin
        // reads by the Access-Control-Allow-Origin grant, and the payload itself by
        // possession of the cart/checkout token in the URL. Denying origin-less
        // requests here would 403 every real browser load of this feature.
        if (\is_string($origin) && '' !== $origin && !\in_array($origin, $config->embeddedAllowedOrigins, true)) {
            $event->setResponse($this->forbidden('Embedded origin is not allowlisted for this sales channel.'));

            return;
        }

        $request->attributes->set('ucp_embedded_allowed_origins', $config->embeddedAllowedOrigins);

        if (Request::METHOD_OPTIONS === $request->getMethod()) {
            $event->setResponse($this->preflight($origin, $config));
        }
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->isEmbeddedRequest($request->getPathInfo())) {
            return;
        }

        $config = $this->configService->getConfig($this->domainResolver->resolveByRequest($request)?->salesChannelId);
        $servesEmbeddedTransport = $this->servesEmbeddedTransport($config);
        $frameAncestors = $servesEmbeddedTransport && [] !== $config->embeddedFrameAncestors ? $config->embeddedFrameAncestors : ["'self'"];
        $response = $event->getResponse();
        $origin = $request->headers->get('origin');

        $response->headers->set('Content-Security-Policy', 'frame-ancestors '.implode(' ', $frameAncestors));
        $response->headers->remove('X-Frame-Options');
        $vary = array_filter(array_map('trim', explode(',', $response->headers->get('Vary', ''))));
        $vary[] = 'Origin';
        $response->headers->set('Vary', implode(', ', array_values(array_unique($vary))));

        // The embedded URL carries the cart/checkout token and the body carries buyer
        // PII, so keep the page out of shared caches, search indexes, and Referer
        // headers on outbound navigations (e.g. the continue-checkout CTA).
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        if ($servesEmbeddedTransport && \is_string($origin) && \in_array($origin, $config->embeddedAllowedOrigins, true)) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
        }
    }

    /**
     * Mirrors the SDK's `ucp_embedded_primary` and `ucp_embedded_<version>` routes
     * (DynamicVersionRouteLoader): the type and version requirements are the route's own.
     * The path is matched rather than `_route`, because this listener runs at priority
     * 10000, before Symfony's RouterListener has set `_route`. A path-prefixed sales channel
     * (`/de/...`) arrives here with the prefix already stripped by Shopware's RequestTransformer.
     */
    private function isEmbeddedRequest(string $path): bool
    {
        return 1 === preg_match('#^/ucp/(?:\d{4}-\d{2}-\d{2}/)?embedded/(?:cart|checkout|payment-action)/[^/]+$#', $path);
    }

    private function servesEmbeddedTransport(UcpConfig $config): bool
    {
        return \in_array(Transport::Embedded, $config->runtimeTransports(), true);
    }

    private function transportNotServed(): Response
    {
        return SymfonyHttpBridge::toSymfonyResponse(
            $this->errors->render(ProtocolErrorCatalog::resolve(new UcpProtocolException(ProtocolErrorCode::EndpointNotFound))),
        );
    }

    private function forbidden(string $message): JsonResponse
    {
        return new JsonResponse([
            'ucp' => [
                'status' => 'error',
            ],
            'messages' => [[
                'type' => 'error',
                'content' => $message,
            ]],
        ], Response::HTTP_FORBIDDEN);
    }

    private function preflight(?string $origin, UcpConfig $config): Response
    {
        $response = new Response('', Response::HTTP_NO_CONTENT);
        $frameAncestors = [] !== $config->embeddedFrameAncestors ? $config->embeddedFrameAncestors : ["'self'"];

        // Origin-less OPTIONS requests (non-browser agents) get no CORS grant;
        // the allow-origin header is only meaningful for an allowlisted origin.
        if (\is_string($origin) && '' !== $origin) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
        }
        $response->headers->set('Access-Control-Allow-Methods', 'GET, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Accept');
        $response->headers->set('Content-Security-Policy', 'frame-ancestors '.implode(' ', $frameAncestors));
        $response->headers->remove('X-Frame-Options');
        $response->headers->set('Vary', 'Origin');

        return $response;
    }
}
