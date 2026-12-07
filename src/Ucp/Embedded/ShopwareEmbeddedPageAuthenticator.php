<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Embedded;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPage;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPageAuthenticatorInterface;

/**
 * Accepts an embedded page load whose auth query parameter (`ec_auth` on a checkout page, `ep_auth`
 * on a cart page) is an {@see EmbeddedAuthToken} for this sales channel, page type and resource id. The runtime configuration's tenant id is the
 * sales channel id ({@see \Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigResolver}).
 *
 * @internal
 */
#[Package('checkout')]
final class ShopwareEmbeddedPageAuthenticator implements EmbeddedPageAuthenticatorInterface
{
    public function __construct(
        private readonly EmbeddedAuthToken $tokens,
    ) {
    }

    public function authenticate(EmbeddedPage $page): bool
    {
        // all() rather than get(): get() throws on `ec_auth[]=...`, which is a refusal, not a failure.
        $token = $page->request->query->all()[EmbeddedAuthToken::queryParameter($page->type)] ?? null;
        $salesChannelId = $page->context->config->tenantId;

        return \is_string($token)
            && '' !== $token
            && null !== $salesChannelId
            && $this->tokens->verify($token, $salesChannelId, $page->type, $page->id);
    }
}
