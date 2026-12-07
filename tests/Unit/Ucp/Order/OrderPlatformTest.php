<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Order;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Tests\Unit\BuildsUcpRequestContext;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;
use Ucp\Sdk\Domain\Common\JsonObject;
use Ucp\Sdk\Domain\Profile\PlatformProfile;
use Ucp\Sdk\Domain\Profile\ProfileEntity;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * @internal
 */
#[CoversClass(OrderPlatform::class)]
final class OrderPlatformTest extends TestCase
{
    use BuildsUcpRequestContext;

    private const PROFILE_URI = 'https://platform.test/profile.json';

    #[Test]
    public function testThePlatformIsItsProfileScopeWithTheWebhookUrlOfItsOrderCapabilityAndTheBusinessBaseUri(): void
    {
        $platform = OrderPlatform::fromRequestContext($this->requestFrom(new PlatformProfile(self::PROFILE_URI, '2026-08-25', capabilities: [
            'dev.ucp.shopping.order' => [new ProfileEntity('dev.ucp.shopping.order', '2026-08-25', config: new JsonObject(['webhook_url' => 'https://platform.test/webhooks']))],
        ])));

        self::assertEquals(new OrderPlatform(hash('sha256', self::PROFILE_URI), 'https://platform.test/webhooks', 'https://shop.test'), $platform);
    }

    #[Test]
    public function testAPlatformWithoutAnOrderWebhookUrlHasNone(): void
    {
        $platform = OrderPlatform::fromRequestContext($this->requestFrom(new PlatformProfile(self::PROFILE_URI, '2026-08-25', capabilities: [
            'dev.ucp.shopping.order' => [new ProfileEntity('dev.ucp.shopping.order', '2026-08-25')],
        ])));

        self::assertNotNull($platform);
        self::assertNull($platform->webhookUrl);
    }

    #[Test]
    public function testAWebhookUrlLongerThanTheStoredColumnIsDropped(): void
    {
        $platform = OrderPlatform::fromRequestContext($this->requestFrom(new PlatformProfile(self::PROFILE_URI, '2026-08-25', capabilities: [
            'dev.ucp.shopping.order' => [new ProfileEntity('dev.ucp.shopping.order', '2026-08-25', config: new JsonObject(['webhook_url' => 'https://platform.test/'.str_repeat('a', 2048)]))],
        ])));

        self::assertNotNull($platform);
        self::assertNull($platform->webhookUrl);
    }

    #[Test]
    public function testARequestWithoutAPlatformProfileNamesNoPlatform(): void
    {
        self::assertNull(OrderPlatform::fromRequestContext(self::ucpRequestContext()));
    }

    private function requestFrom(PlatformProfile $profile): RequestContext
    {
        return self::ucpRequestContext()->withAttribute(RequestContext::ATTR_PLATFORM_PROFILE, $profile);
    }
}
