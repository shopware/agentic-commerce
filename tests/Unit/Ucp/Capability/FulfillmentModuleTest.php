<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Capability;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Capability\FulfillmentModule;

/** @internal */
#[CoversClass(FulfillmentModule::class)]
final class FulfillmentModuleTest extends TestCase
{
    #[Test]
    public function testItAdvertisesTheFulfillmentExtensionWithoutOperations(): void
    {
        $module = new FulfillmentModule();

        self::assertSame(['dev.ucp.shopping.fulfillment'], $module->capabilities());
        self::assertSame([], $module->operations());
    }
}
