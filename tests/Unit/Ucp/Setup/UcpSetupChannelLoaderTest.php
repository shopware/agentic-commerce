<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Setup;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Swag\AgenticCommerce\System\SalesChannel\SalesChannelTypeClassification;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupChannel;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupChannelLoader;

/**
 * @internal
 */
#[CoversClass(UcpSetupChannelLoader::class)]
#[CoversClass(UcpSetupChannel::class)]
class UcpSetupChannelLoaderTest extends TestCase
{
    use BuildsSetupChannelLoader;

    public function testItLoadsOnlyStorefrontChannelsOrderedByName(): void
    {
        $loader = $this->setupChannelLoader([
            ['id' => 'c', 'name' => 'storefront 10'],
            ['id' => 'feed', 'name' => 'Feed', 'type' => SalesChannelTypeClassification::Other],
            ['id' => 'a', 'name' => 'Storefront 2'],
        ]);

        $channels = $loader->storefrontChannels(Context::createDefaultContext());

        static::assertSame(['a', 'c'], array_keys($channels));
    }

    public function testItMapsTheChannelStateAndDomains(): void
    {
        $loader = $this->setupChannelLoader([
            ['id' => 'a', 'name' => 'Storefront', 'active' => false, 'maintenance' => true, 'domains' => ['https://a.example', 'https://a.example/de']],
        ]);

        $channel = $loader->storefrontChannels(Context::createDefaultContext(), ['a'])['a'];

        static::assertSame('a', $channel->id);
        static::assertSame('Storefront', $channel->name);
        static::assertFalse($channel->active);
        static::assertTrue($channel->maintenance);
        static::assertSame([['url' => 'https://a.example'], ['url' => 'https://a.example/de']], $channel->domains);
    }

    public function testItLoadsOnlyTheRequestedChannels(): void
    {
        $loader = $this->setupChannelLoader([
            ['id' => 'a', 'name' => 'A'],
            ['id' => 'b', 'name' => 'B'],
        ]);

        static::assertSame(['b'], array_keys($loader->storefrontChannels(Context::createDefaultContext(), ['b'])));
        static::assertSame([], $loader->storefrontChannels(Context::createDefaultContext(), []));
    }

    public function testItReturnsOnlyIdsThatExist(): void
    {
        $loader = $this->setupChannelLoader([['id' => 'a', 'name' => 'A']]);

        static::assertSame(['a'], $loader->existingIds(['a', 'gone'], Context::createDefaultContext()));
        static::assertSame([], $loader->existingIds([], Context::createDefaultContext()));
    }
}
