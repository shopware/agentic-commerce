<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Embedded;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Ucp\Sdk\Domain\Common\MinorUnits;
use Ucp\Sdk\Enum\UcpResponseStatus;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPage;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPageRendererInterface;

/**
 * Renders the embedded cart and checkout pages for the SDK's EmbeddedController.
 *
 * The resource is read through {@see EmbeddedPage::read()}, which runs `get_cart` or `get_checkout`
 * through the SDK's operation bus, so the page and the Embedded Protocol messages it posts show the
 * resource exactly as the REST binding returns it. The page speaks the Embedded Protocol of UCP
 * (`embedded-protocol.md`): JSON-RPC 2.0 over `postMessage` with the `ec.*` methods of the
 * checkout binding or the `ep.cart.*` methods of the cart binding. The controller
 * has already resolved the runtime configuration, refused a disabled transport or a foreign
 * Origin and asked the authenticators; `read()` refuses an unauthenticated load with `403
 * access_denied`, which the controller renders with the embedded headers.
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareEmbeddedPageRenderer implements EmbeddedPageRendererInterface
{
    public function __construct(
        private readonly Environment $twig,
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

        $resource = $result->body;
        $data = $resource;
        unset($data['ucp']);

        $isCheckout = 'checkout' === $page->type;
        // The checkout binding names its query parameters `ec_*`, the cart binding `ep_*`
        // (`shopping/checkout/embedded.md` and `shopping/cart/embedded.md`, "Loading an Embedded ... URL").
        $parameterPrefix = $isCheckout ? 'ec_' : 'ep_';
        $query = $page->request->query->all();
        $requestedVersion = $query[$parameterPrefix.'version'] ?? null;

        // The listener supplies the sales-channel allowlist for origin-less iframe loads.
        $allowedOrigins = $page->request->attributes->get('ucp_embedded_allowed_origins', []);
        $state = [
            'methodPrefix' => $isCheckout ? 'ec' : 'ep.cart',
            'resourceName' => $page->type,
            'nativeGlobal' => $isCheckout ? 'EmbeddedCheckoutProtocol' : 'EmbeddedCartProtocol',
            'version' => $page->context->version()->value,
            'requestedVersion' => \is_string($requestedVersion) && '' !== $requestedVersion ? $requestedVersion : null,
            'targetOrigin' => $page->verifiedOrigin,
            'allowedOrigins' => $allowedOrigins,
            // `checkout.json` and `cart.json` require `ucp`, so `ec.start` carries the resource with it.
            'resource' => $resource,
        ];

        return new Response($this->twig->render('@SwagAgenticCommerce/ucp/embedded/page.html.twig', [
            'type' => $page->type,
            'id' => $page->id,
            'title' => $isCheckout ? 'Checkout session' : 'Cart',
            'data' => $data,
            'colorScheme' => $this->colorScheme($query[$parameterPrefix.'color_scheme'] ?? null),
            'minorUnitExponent' => $this->minorUnitExponent($data),
            'stateJson' => json_encode($state, \JSON_THROW_ON_ERROR | \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_AMP | \JSON_HEX_QUOT),
        ]), Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Vary' => 'Origin',
        ]);
    }

    /**
     * `light` and `dark` override the buyer's system preference; without a value, or with a value the
     * binding does not define, the page follows `prefers-color-scheme`
     * (`shopping/checkout/embedded.md`, "Color Scheme": businesses MAY ignore unsupported values).
     */
    private function colorScheme(mixed $requested): ?string
    {
        return match ($requested) {
            'light', 'dark' => $requested,
            default => null,
        };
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
