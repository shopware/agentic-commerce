<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Embedded;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Common\EmbeddedSession;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * Offers a cart or checkout session for embedding when the sales channel serves the embedded page.
 *
 * `shopping/checkout/embedded.md` ("Per-Checkout Configuration") and `shopping/cart/embedded.md`
 * ("Per-Cart Configuration"): a business MUST put an embedded service binding with
 * `config.delegate` into the response of a session that can be embedded, and the host then loads
 * `continue_url` in an embedded context. So an offered session continues on the SDK's embedded
 * page (`/ucp/embedded/{type}/{id}`, or `/ucp/{version}/embedded/{type}/{id}` for a version that is
 * not the primary one) with an {@see EmbeddedAuthToken} for exactly that page in `ec_auth` (checkout)
 * or `ep_auth` (cart); the host appends `ec_version` / `ep_version` and its other parameters. The
 * binding accepts no delegations: the page handles nothing on the host's behalf. It advertises both
 * color schemes, which the page applies from `ec_color_scheme` / `ep_color_scheme`.
 *
 * The channel serves the page when the embedded transport is enabled and both embedded origins and
 * frame ancestors are configured ({@see EmbeddedResponseListener} refuses every page load otherwise). Any other session
 * is redirect-only and continues on the merchant's URL, if there is one.
 *
 * @internal
 */
#[Package('checkout')]
final class EmbeddedSessionOffer
{
    public function __construct(
        private readonly EmbeddedAuthToken $tokens,
    ) {
    }

    /**
     * @param 'cart'|'checkout' $type
     * @param string|null       $redirectUrl the merchant's `continue_url` for a redirect-only session
     */
    public function continuation(string $type, string $id, ?string $redirectUrl, RequestContext $context): SessionContinuation
    {
        $salesChannelId = $context->config->tenantId;

        if (null === $salesChannelId || !$this->servesEmbeddedPage($context)) {
            return new SessionContinuation($redirectUrl);
        }

        $protocol = $context->config->protocol;
        $version = $context->version();
        $versionSegment = $version === $protocol->primaryVersion ? '' : '/'.$version->value;
        $pageUrl = \sprintf(
            '%s/ucp%s/embedded/%s/%s?%s',
            $protocol->baseUri,
            $versionSegment,
            $type,
            rawurlencode($id),
            http_build_query([EmbeddedAuthToken::queryParameter($type) => $this->tokens->issue($salesChannelId, $type, $id)->token], '', '&', \PHP_QUERY_RFC3986),
        );

        return new SessionContinuation($pageUrl, new EmbeddedSession([], ['light', 'dark']));
    }

    private function servesEmbeddedPage(RequestContext $context): bool
    {
        return $context->config->transport->isEnabled(Transport::Embedded)
            && [] !== $context->config->transport->allowedEmbeddedOrigins
            && [] !== $context->config->transport->embeddedFrameAncestors;
    }
}
