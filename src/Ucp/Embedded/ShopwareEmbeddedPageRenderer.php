<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Embedded;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutContinueUrlBuilderInterface;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Ucp\Sdk\Domain\Common\MinorUnits;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Enum\UcpResponseStatus;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPage;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPageRendererInterface;

/**
 * Renders the embedded cart and checkout pages for the SDK's EmbeddedController.
 *
 * The resource is read through {@see EmbeddedPage::read()}, which runs `get_cart` or `get_checkout`
 * through the SDK's operation bus, so the page and the `ucp.embedded.state` message it posts show
 * the resource exactly as the REST binding returns it, without the `ucp` envelope. The controller
 * has already resolved the runtime configuration, refused a disabled transport or a foreign
 * Origin and asked the authenticators; `read()` refuses an unauthenticated load with `403
 * access_denied`, which the controller renders with the embedded headers.
 *
 * The "Continue checkout" link hands the buyer over to the session's `continue_url`. A session
 * offered for embedding ({@see EmbeddedSessionOffer}) continues on this very page, so its link is
 * the merchant's `continueUrlTemplate` instead, and there is none without a template.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareEmbeddedPageRenderer implements EmbeddedPageRendererInterface
{
    public function __construct(
        private readonly Environment $twig,
        private readonly CheckoutContinueUrlBuilderInterface $continueUrlBuilder,
    ) {
    }

    public function render(EmbeddedPage $page): ?Response
    {
        $result = $page->read();

        if (null === $result) {
            return null;
        }

        // REST answers a missing resource as a business outcome with HTTP 200; a page load
        // answers 404, so that a browser or crawler does not treat the error body as the page.
        // The controller renders the exception as `not_found` with status 404. Any other business
        // outcome of a read is unexpected and becomes an internal error.
        if (UcpResponseStatus::Error === $result->status) {
            if (\in_array('not_found', array_column($result->body['messages'] ?? [], 'code'), true)) {
                throw ResourceNotFoundException::forResource($page->type, $page->id);
            }

            throw new \UnexpectedValueException(\sprintf('Reading the embedded %s failed with a business outcome.', $page->type));
        }

        $data = $result->body;
        unset($data['ucp']);
        $continueUrl = self::offersEmbedding($result->body)
            ? $this->merchantContinueUrl($page)
            : (\is_string($data['continue_url'] ?? null) ? $data['continue_url'] : null);

        // The listener supplies the sales-channel allowlist for origin-less iframe loads.
        $allowedOrigins = $page->request->attributes->get('ucp_embedded_allowed_origins', []);
        $state = [
            'channel' => 'ucp.embedded',
            'type' => $page->type,
            'id' => $page->id,
            'targetOrigin' => $page->verifiedOrigin,
            'allowedOrigins' => $allowedOrigins,
            'data' => $data,
        ];

        return new Response($this->twig->render('@SwagAgenticCommerce/ucp/embedded/page.html.twig', [
            'type' => $page->type,
            'id' => $page->id,
            'title' => 'checkout' === $page->type ? 'Checkout session' : 'Cart',
            'data' => $data,
            'continueUrl' => $continueUrl,
            'minorUnitExponent' => $this->minorUnitExponent($data),
            'stateJson' => json_encode($state, \JSON_THROW_ON_ERROR | \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_AMP | \JSON_HEX_QUOT),
        ]), Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Vary' => 'Origin',
        ]);
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private static function offersEmbedding(array $body): bool
    {
        foreach ($body['ucp']['services'] ?? [] as $bindings) {
            foreach (\is_array($bindings) ? $bindings : [] as $binding) {
                if (Transport::Embedded->value === ($binding['transport'] ?? null)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function merchantContinueUrl(EmbeddedPage $page): ?string
    {
        $salesChannelId = $page->context->config->tenantId;

        return 'checkout' === $page->type && null !== $salesChannelId ? $this->continueUrlBuilder->build($page->id, $salesChannelId) : null;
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
