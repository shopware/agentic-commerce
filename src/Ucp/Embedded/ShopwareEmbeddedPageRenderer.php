<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Embedded;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Cart\CartReference;
use Ucp\Sdk\Domain\Common\MinorUnits;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Enum\UcpProtocolVersion;
use Ucp\Sdk\Error\ProtocolErrorCatalog;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Error\RestErrorRenderer;
use Ucp\Sdk\Kernel\Operation\OperationRegistry;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Module\CheckoutModule;
use Ucp\Sdk\Protocol\ProtocolPackRegistry;
use Ucp\Sdk\Provider\CartProviderInterface;
use Ucp\Sdk\Provider\CheckoutProviderInterface;
use Ucp\Sdk\Service\RuntimeConfigResolverInterface;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPageRendererInterface;
use Ucp\Sdk\Symfony\Bridge\SymfonyHttpBridge;

/**
 * Renders the embedded cart and checkout pages for the SDK's EmbeddedController.
 *
 * The resource is read through the same SDK providers REST uses and encoded with the protocol
 * pack of the request's UCP version, so the page and the `ucp.embedded.state` message it posts
 * show the resource in its wire shape, without the `ucp` envelope. The controller has already
 * resolved the runtime configuration and refused a disabled transport or a foreign Origin before
 * it calls this renderer; the renderer resolves the configuration again because the controller
 * does not pass it on.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareEmbeddedPageRenderer implements EmbeddedPageRendererInterface
{
    private const CART_GET = 'get_cart';

    public function __construct(
        private readonly CartProviderInterface $cartProvider,
        private readonly CheckoutProviderInterface $checkoutProvider,
        private readonly OperationRegistry $operations,
        private readonly ProtocolPackRegistry $packs,
        private readonly RuntimeConfigResolverInterface $runtimeConfigResolver,
        private readonly SymfonyHttpBridge $bridge,
        private readonly RestErrorRenderer $errors,
        private readonly Environment $twig,
    ) {
    }

    public function render(string $type, string $id, Request $request): ?Response
    {
        $operation = match ($type) {
            'cart' => self::CART_GET,
            'checkout' => CheckoutModule::GET,
            default => null,
        };
        $definition = null === $operation ? null : $this->operations->get($operation);

        if (null === $definition) {
            return null;
        }

        $context = $this->context($request);

        try {
            $resource = 'cart' === $type
                ? $this->cartProvider->get(new CartReference($id), $context)
                : $this->checkoutProvider->get($id, $context);
        } catch (ResourceNotFoundException $notFound) {
            // REST answers a missing resource as a business outcome with HTTP 200; a page load
            // answers 404, so that a browser or crawler does not treat the error body as the page.
            return SymfonyHttpBridge::toSymfonyResponse($this->errors->render(ProtocolErrorCatalog::resolve($notFound)))
                ->setStatusCode(Response::HTTP_NOT_FOUND);
        }

        $data = $context->requirePack()->wireEncoder()->encode($definition, $resource);

        // The listener supplies the sales-channel allowlist for origin-less iframe loads.
        $allowedOrigins = $request->attributes->get('ucp_embedded_allowed_origins', []);
        $state = [
            'channel' => 'ucp.embedded',
            'type' => $type,
            'id' => $id,
            'targetOrigin' => $request->headers->get('origin'),
            'allowedOrigins' => $allowedOrigins,
            'data' => $data,
        ];

        return new Response($this->twig->render('@SwagAgenticCommerce/ucp/embedded/page.html.twig', [
            'type' => $type,
            'id' => $id,
            'title' => 'checkout' === $type ? 'Checkout session' : 'Cart',
            'data' => $data,
            'minorUnitExponent' => $this->minorUnitExponent($data),
            'stateJson' => json_encode($state, \JSON_THROW_ON_ERROR | \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_AMP | \JSON_HEX_QUOT),
        ]), Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Vary' => 'Origin',
        ]);
    }

    private function context(Request $request): RequestContext
    {
        $http = $this->bridge->toSdkRequest($request, false);
        $config = $this->runtimeConfigResolver->resolve($http);
        $version = $this->version($request, $config);

        return new RequestContext(
            Transport::Embedded,
            $http,
            $config,
            bin2hex(random_bytes(16)),
            $version,
            $this->packs->get($version),
        );
    }

    /**
     * The version of the versioned embedded route, else the primary version, as the controller
     * picks it.
     */
    private function version(Request $request, RuntimeConfig $config): UcpProtocolVersion
    {
        $routeVersion = $request->attributes->get('_ucp_version');

        return (\is_string($routeVersion) ? UcpProtocolVersion::tryFrom($routeVersion) : null) ?? $config->protocol->primaryVersion;
    }

    /**
     * Amounts on the wire are minor units; the page divides them by 10^exponent of the currency.
     *
     * @param array<array-key, mixed> $data
     */
    private function minorUnitExponent(array $data): int
    {
        $currency = $data['currency'] ?? null;

        return \is_string($currency) && '' !== $currency ? MinorUnits::exponent($currency) : 2;
    }
}
