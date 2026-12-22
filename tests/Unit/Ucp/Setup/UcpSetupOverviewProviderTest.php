<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Setup;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Swag\AgenticCommerce\AgenticFiles\AgenticFilesCoreBridgeInterface;
use Swag\AgenticCommerce\System\SalesChannel\SalesChannelTypeClassification;
use Swag\AgenticCommerce\Tests\Unit\InMemoryUcpConfigRepository;
use Swag\AgenticCommerce\Tests\Unit\UcpSigningKeyServiceTestSigningKeyManager;
use Swag\AgenticCommerce\Tests\Unit\UcpSigningKeyServiceTestTenantRepository;
use Swag\AgenticCommerce\Ucp\Admin\SigningKey\UcpSigningKeyService;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Config\Validation\UcpConfigValidator;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupOverviewProvider;

/**
 * @internal
 */
#[CoversClass(UcpSetupOverviewProvider::class)]
class UcpSetupOverviewProviderTest extends TestCase
{
    use BuildsSetupChannelLoader;

    private const SHOP = '0191aaaaaaaa7000aaaaaaaaaaaaaaaa';
    private const OTHER_SHOP = '0191bbbbbbbb7000bbbbbbbbbbbbbbbb';

    private UcpSigningKeyServiceTestTenantRepository $keys;

    private AgenticFilesCoreBridgeInterface $files;

    protected function setUp(): void
    {
        $this->keys = new UcpSigningKeyServiceTestTenantRepository();
        $this->files = $this->createStub(AgenticFilesCoreBridgeInterface::class);
    }

    public function testAShopWithoutStorefrontChannelsHasNothingToSetUp(): void
    {
        $overview = $this->provider(new InMemoryUcpConfigRepository(), [
            ['id' => self::SHOP, 'name' => 'Headless', 'type' => SalesChannelTypeClassification::Headless],
        ])->overview(Context::createDefaultContext());

        static::assertSame('no_storefront_channels', $overview['status']);
        static::assertSame(0, $overview['storefrontSalesChannelCount']);
    }

    public function testEveryStorefrontWithUcpOffIsACandidateWithItsNotes(): void
    {
        $configs = new InMemoryUcpConfigRepository([
            self::OTHER_SHOP => UcpConfig::fromArray(['signaturePolicy' => 'log']),
        ]);

        $overview = $this->provider($configs, [
            ['id' => self::SHOP, 'name' => 'Shop', 'active' => false, 'domains' => []],
            ['id' => self::OTHER_SHOP, 'name' => 'Other shop'],
        ])->overview(Context::createDefaultContext());

        static::assertSame('setup_needed', $overview['status']);
        static::assertSame([
            [
                'salesChannelId' => self::OTHER_SHOP,
                'name' => 'Other shop',
                'salesChannelActive' => true,
                'hints' => [['severity' => 'info', 'code' => 'existing_settings_kept']],
            ],
            [
                'salesChannelId' => self::SHOP,
                'name' => 'Shop',
                'salesChannelActive' => false,
                'hints' => [['severity' => 'warning', 'code' => 'no_storefront_domain'], ['severity' => 'info', 'code' => 'sales_channel_inactive']],
            ],
        ], $overview['candidates']);
    }

    public function testTheShopIsReadyOnceEveryStorefrontHasUcpOnAndProblemsStillShow(): void
    {
        $configs = new InMemoryUcpConfigRepository([
            self::SHOP => UcpConfig::fromArray(['active' => true]),
        ]);
        $this->files = $this->createStub(AgenticFilesCoreBridgeInterface::class);
        $this->files->method('describeForSalesChannels')->willReturn([
            self::SHOP => ['llms.txt' => 'disabled', 'agents.md' => 'enabled', '.well-known/ai-catalog.json' => 'missing'],
        ]);

        $overview = $this->provider($configs, [['id' => self::SHOP, 'name' => 'Shop']])->overview(Context::createDefaultContext());

        static::assertSame('ready', $overview['status']);
        static::assertSame([], $overview['candidates']);
        static::assertCount(1, $overview['needsAttention']);
        static::assertSame(
            ['no_active_signing_key', 'ai_file_disabled', 'ai_file_missing'],
            array_column($overview['needsAttention'][0]['findings'], 'code'),
        );
    }

    public function testAnUnreadableConfigIsReportedInsteadOfFailingThePage(): void
    {
        $configs = $this->createMock(UcpConfigRepositoryInterface::class);
        $configs->method('findMany')->willThrowException(new \RuntimeException('Corrupt row.'));
        $configs->method('find')->willReturnCallback(static function (string $id): ?UcpConfig {
            if (self::SHOP === $id) {
                throw new \RuntimeException('Corrupt row.');
            }

            return null;
        });

        $overview = $this->provider($configs, [
            ['id' => self::SHOP, 'name' => 'Shop'],
            ['id' => self::OTHER_SHOP, 'name' => 'Other shop'],
        ])->overview(Context::createDefaultContext());

        static::assertSame('setup_needed', $overview['status']);
        static::assertSame([self::OTHER_SHOP], array_column($overview['candidates'], 'salesChannelId'));
        static::assertSame([
            ['salesChannelId' => self::SHOP, 'name' => 'Shop', 'findings' => [['severity' => 'error', 'code' => 'config_unreadable']]],
        ], $overview['needsAttention']);
    }

    /**
     * @param list<array{id: string, name: string, active?: bool, maintenance?: bool, domains?: list<string>, type?: SalesChannelTypeClassification}> $channels
     */
    private function provider(UcpConfigRepositoryInterface $configs, array $channels): UcpSetupOverviewProvider
    {
        return new UcpSetupOverviewProvider(
            $this->setupChannelLoader($channels),
            new UcpConfigService($configs, $this->createStub(LegacyConfigStoreInterface::class)),
            new UcpSigningKeyService($this->keys, new UcpSigningKeyServiceTestSigningKeyManager()),
            new UcpConfigValidator(),
            $this->files,
        );
    }
}
