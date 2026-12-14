<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Setup;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupChannel;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupClassifier;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupStatus;

/**
 * @internal
 */
#[CoversClass(UcpSetupClassifier::class)]
class UcpSetupClassifierTest extends TestCase
{
    /**
     * @param array<string, mixed> $stored
     */
    #[DataProvider('untunedConfigs')]
    public function testAConfigStillOnItsDefaultsIsUntuned(array $stored): void
    {
        static::assertSame(UcpSetupStatus::Untuned, UcpSetupClassifier::classify(UcpConfig::fromArray($stored)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function untunedConfigs(): iterable
    {
        yield 'never configured' => [[]];
        yield 'capabilities ticked again in another order' => [['enabledCapabilities' => ['order', 'checkout', 'discount', 'cart', 'catalog']]];
        yield 'platform policy alone does not count as tuning' => [['platformPolicy' => 'all']];
    }

    /**
     * @param array<string, mixed> $stored
     */
    #[DataProvider('tunedConfigs')]
    public function testAConfigTheMerchantChangedIsTunedWhileUcpIsOff(array $stored): void
    {
        static::assertSame(UcpSetupStatus::TunedInactive, UcpSetupClassifier::classify(UcpConfig::fromArray($stored)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function tunedConfigs(): iterable
    {
        yield 'a development run of ucp:setup' => [['signaturePolicy' => 'log', 'platformAllowlist' => ['localhost']]];
        yield 'fewer capabilities' => [['enabledCapabilities' => ['catalog']]];
        yield 'another transport' => [['enabledTransports' => ['rest', 'mcp']]];
        yield 'a pinned profile domain' => [['profileDomain' => 'https://shop.example']];
    }

    public function testAnActiveConfigIsActiveWhateverItHolds(): void
    {
        static::assertSame(UcpSetupStatus::Active, UcpSetupClassifier::classify(UcpConfig::fromArray(['active' => true, 'signaturePolicy' => 'log'])));
    }

    public function testChannelHintsNameKeptSettingsAnInactiveChannelAndMaintenance(): void
    {
        $channel = new UcpSetupChannel('id', 'Shop', false, true, [['url' => 'https://shop.example']]);

        static::assertSame([
            ['severity' => 'info', 'code' => 'existing_settings_kept'],
            ['severity' => 'info', 'code' => 'sales_channel_inactive'],
            ['severity' => 'warning', 'code' => 'maintenance_mode'],
        ], UcpSetupClassifier::channelHints($channel, UcpSetupStatus::TunedInactive));
        static::assertSame([], UcpSetupClassifier::channelHints(new UcpSetupChannel('id', 'Shop', true, false, []), UcpSetupStatus::Untuned));
    }

    /**
     * @param list<array{url: string}>                    $domains
     * @param list<array{severity: string, code: string}> $expected
     */
    #[DataProvider('domains')]
    public function testDomainHintsUseTheValidatorCodes(array $domains, array $expected): void
    {
        static::assertSame($expected, UcpSetupClassifier::domainHints(new UcpSetupChannel('id', 'Shop', true, false, $domains)));
    }

    /**
     * @return iterable<string, array{list<array{url: string}>, list<array{severity: string, code: string}>}>
     */
    public static function domains(): iterable
    {
        yield 'no domain' => [[], [['severity' => 'warning', 'code' => 'no_storefront_domain']]];
        yield 'only path-prefixed domains' => [[['url' => 'https://shop.example/de']], [['severity' => 'warning', 'code' => 'path_prefixed_domain']]];
        yield 'one root domain is enough' => [[['url' => 'https://shop.example/de'], ['url' => 'https://shop.example/']], []];
    }
}
