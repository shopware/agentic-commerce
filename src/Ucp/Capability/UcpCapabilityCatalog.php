<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Capability;

use Shopware\Core\Framework\Log\Package;

/** @internal */
#[Package('framework')]
final class UcpCapabilityCatalog
{
    public const CONFIG_CATALOG = 'catalog';
    public const CONFIG_CART = 'cart';
    public const CONFIG_DISCOUNT = 'discount';
    public const CONFIG_CHECKOUT = 'checkout';
    public const CONFIG_ORDER = 'order';
    public const CONFIG_IDENTITY_LINKING = 'identity_linking';
    public const CONFIG_PAYMENT_TOKENIZATION = 'payment_tokenization';

    /**
     * Two ids, because the specification defines two.
     *
     * There is no umbrella `dev.ucp.shopping.catalog` at any published release -- checked
     * against the pinned schema trees for both 2026-04-08 and 2026-08-25 -- so publishing
     * one matched nothing a conformant peer negotiates on, and every catalog operation was
     * refused as outside the negotiated intersection. It read as an empty catalogue rather
     * than as a rejected capability, which is a long way from the cause.
     */
    public const DESCRIPTOR_CATALOG_SEARCH = 'dev.ucp.shopping.catalog.search';
    public const DESCRIPTOR_CATALOG_LOOKUP = 'dev.ucp.shopping.catalog.lookup';
    public const DESCRIPTOR_CART = 'dev.ucp.shopping.cart';
    public const DESCRIPTOR_DISCOUNT = 'dev.ucp.shopping.discount';
    public const DESCRIPTOR_CHECKOUT = 'dev.ucp.shopping.checkout';
    public const DESCRIPTOR_FULFILLMENT = 'dev.ucp.shopping.fulfillment';
    public const DESCRIPTOR_ORDER = 'dev.ucp.shopping.order';
    public const DESCRIPTOR_IDENTITY_LINKING = 'dev.ucp.common.identity_linking';
    public const DESCRIPTOR_PAYMENT_TOKENIZATION = 'dev.ucp.shopping.payment_tokenization';

    /**
     * The capability ids each admin config key enables.
     *
     * Fulfillment has no switch of its own: the checkout needs a shipping destination to place an
     * order, and the fulfillment extension is the only place a platform can send one, so it is
     * enabled with the checkout it extends.
     *
     * @return array<string, non-empty-list<string>>
     */
    private static function definitions(): array
    {
        return [
            self::CONFIG_CATALOG => [self::DESCRIPTOR_CATALOG_SEARCH, self::DESCRIPTOR_CATALOG_LOOKUP],
            self::CONFIG_CART => [self::DESCRIPTOR_CART],
            self::CONFIG_DISCOUNT => [self::DESCRIPTOR_DISCOUNT],
            self::CONFIG_CHECKOUT => [self::DESCRIPTOR_CHECKOUT, self::DESCRIPTOR_FULFILLMENT],
            self::CONFIG_ORDER => [self::DESCRIPTOR_ORDER],
            self::CONFIG_IDENTITY_LINKING => [self::DESCRIPTOR_IDENTITY_LINKING],
            self::CONFIG_PAYMENT_TOKENIZATION => [self::DESCRIPTOR_PAYMENT_TOKENIZATION],
        ];
    }

    /**
     * @return list<string>
     */
    public static function defaultConfigKeys(): array
    {
        return [
            self::CONFIG_CATALOG,
            self::CONFIG_CART,
            self::CONFIG_DISCOUNT,
            self::CONFIG_CHECKOUT,
            self::CONFIG_ORDER,
        ];
    }

    /**
     * @return list<string>
     */
    public static function allConfigKeys(): array
    {
        return array_keys(self::definitions());
    }

    /**
     * @param list<string> $configKeys
     *
     * @return list<string>
     */
    public static function descriptorNamesForConfigKeys(array $configKeys): array
    {
        $descriptors = [];

        foreach ($configKeys as $configKey) {
            foreach (self::descriptorNamesForConfigKey($configKey) as $descriptor) {
                $descriptors[] = $descriptor;
            }
        }

        return array_values(array_unique($descriptors));
    }

    /**
     * @return list<string>
     */
    public static function descriptorNamesForConfigKey(string $configKey): array
    {
        return self::definitions()[$configKey] ?? [];
    }
}
