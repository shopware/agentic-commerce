<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Embedded;

use Shopware\Core\Framework\Log\Package;

/**
 * Issues and checks the auth token of an embedded cart or checkout page load: `ec_auth` on a
 * checkout page, `ep_auth` on a cart page ({@see self::queryParameter()}).
 *
 * UCP leaves the token format to the business (`checkout/embedded.md`, "Authentication"). This
 * plugin's token is `v1.<payload>.<mac>`:
 *
 * - `<payload>` is the base64url (unpadded) JSON object `{"sc": <sales channel id>, "t": <page
 *   type>, "id": <resource id>, "exp": <unix time>}`;
 * - `<mac>` is the base64url (unpadded) HMAC-SHA256 of `v1.<payload>`, keyed with
 *   HMAC-SHA256(`APP_SECRET`, `swag-agentic-commerce/ucp-embedded-auth`).
 *
 * A token opens exactly one page (sales channel, type and id) until it expires. It is a bearer
 * credential: whoever holds the URL can show the page, as with any `continue_url`.
 *
 * @internal
 */
#[Package('checkout')]
final class EmbeddedAuthToken
{
    public const CHECKOUT_QUERY_PARAMETER = 'ec_auth';

    public const CART_QUERY_PARAMETER = 'ep_auth';

    public const DEFAULT_TTL_SECONDS = 3600;

    private const VERSION = 'v1';

    private const KEY_CONTEXT = 'swag-agentic-commerce/ucp-embedded-auth';

    private readonly string $key;

    public function __construct(
        #[\SensitiveParameter]
        string $appSecret,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ) {
        if ('' === $appSecret) {
            throw new \InvalidArgumentException('The embedded page token needs a non-empty APP_SECRET.');
        }

        $this->key = hash_hmac('sha256', self::KEY_CONTEXT, $appSecret, true);
    }

    /**
     * The query parameter that carries the token on a page of this type: the checkout binding names it
     * `ec_auth` (`shopping/checkout/embedded.md`, "Loading an Embedded Checkout URL"), the cart binding
     * `ep_auth` (`shopping/cart/embedded.md`, "Loading an Embedded Cart URL").
     */
    public static function queryParameter(string $type): string
    {
        return 'cart' === $type ? self::CART_QUERY_PARAMETER : self::CHECKOUT_QUERY_PARAMETER;
    }

    public function issue(string $salesChannelId, string $type, string $id): IssuedEmbeddedAuthToken
    {
        $expiresAt = time() + $this->ttlSeconds;
        $payload = self::encode(json_encode(['sc' => $salesChannelId, 't' => $type, 'id' => $id, 'exp' => $expiresAt], \JSON_THROW_ON_ERROR));
        $signed = self::VERSION.'.'.$payload;

        return new IssuedEmbeddedAuthToken($signed.'.'.self::encode($this->mac($signed)), $expiresAt);
    }

    public function verify(string $token, string $salesChannelId, string $type, string $id): bool
    {
        $parts = explode('.', $token);
        if (3 !== \count($parts) || self::VERSION !== $parts[0]) {
            return false;
        }

        $mac = self::decode($parts[2]);
        if (null === $mac || !hash_equals($this->mac($parts[0].'.'.$parts[1]), $mac)) {
            return false;
        }

        $json = self::decode($parts[1]);
        $claims = null === $json ? null : json_decode($json, true);
        if (!\is_array($claims) || !\is_int($claims['exp'] ?? null) || $claims['exp'] < time()) {
            return false;
        }

        return ($claims['sc'] ?? null) === $salesChannelId
            && ($claims['t'] ?? null) === $type
            && ($claims['id'] ?? null) === $id;
    }

    private function mac(string $signed): string
    {
        return hash_hmac('sha256', $signed, $this->key, true);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $encoded): ?string
    {
        if ('' === $encoded || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $encoded)) {
            return null;
        }

        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);

        return false === $decoded ? null : $decoded;
    }
}
