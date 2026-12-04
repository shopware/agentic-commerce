<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Capability\UcpCapabilityCatalog;
use Ucp\Sdk\Enum\UcpCapability;

/** @internal */
final class UcpCapabilityCatalogTest extends TestCase
{
    #[Test]
    public function testItMapsConfigKeysToDescriptorNames(): void
    {
        self::assertSame([
            UcpCapabilityCatalog::DESCRIPTOR_CATALOG_SEARCH,
            UcpCapabilityCatalog::DESCRIPTOR_CATALOG_LOOKUP,
            UcpCapabilityCatalog::DESCRIPTOR_ORDER,
            UcpCapabilityCatalog::DESCRIPTOR_IDENTITY_LINKING,
            UcpCapabilityCatalog::DESCRIPTOR_PAYMENT_TOKENIZATION,
        ], UcpCapabilityCatalog::descriptorNamesForConfigKeys([
            UcpCapabilityCatalog::CONFIG_CATALOG,
            UcpCapabilityCatalog::CONFIG_ORDER,
            UcpCapabilityCatalog::CONFIG_IDENTITY_LINKING,
            UcpCapabilityCatalog::CONFIG_PAYMENT_TOKENIZATION,
            'unknown',
        ]));
    }

    #[Test]
    public function testTheCheckoutKeyEnablesTheFulfillmentExtensionWithTheCheckout(): void
    {
        self::assertSame([
            'dev.ucp.shopping.checkout',
            'dev.ucp.shopping.fulfillment',
        ], UcpCapabilityCatalog::descriptorNamesForConfigKey(UcpCapabilityCatalog::CONFIG_CHECKOUT));
    }

    #[Test]
    public function testItKeepsExtensionCapabilitiesOutOfTheDefaultShippingContract(): void
    {
        self::assertSame([
            UcpCapabilityCatalog::CONFIG_CATALOG,
            UcpCapabilityCatalog::CONFIG_CART,
            UcpCapabilityCatalog::CONFIG_DISCOUNT,
            UcpCapabilityCatalog::CONFIG_CHECKOUT,
            UcpCapabilityCatalog::CONFIG_ORDER,
        ], UcpCapabilityCatalog::defaultConfigKeys());
    }

    #[Test]
    public function testEveryIdButPaymentTokenizationIsACapabilityTheSdkServes(): void
    {
        // SDK v1 filters operations and the profile by these ids, so a misspelled one serves
        // nothing for its config key. Payment tokenization has no fixed id: the SDK's
        // TokenizationModule takes the one its host passes.
        $ids = UcpCapabilityCatalog::descriptorNamesForConfigKeys(array_values(array_diff(
            UcpCapabilityCatalog::allConfigKeys(),
            [UcpCapabilityCatalog::CONFIG_PAYMENT_TOKENIZATION],
        )));

        self::assertSame($ids, array_map(static fn (string $id): string => UcpCapability::from($id)->value, $ids));
    }
}
