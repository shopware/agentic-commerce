<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Setup;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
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
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupItemResult;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupPreparer;

/**
 * @internal
 */
#[CoversClass(UcpSetupPreparer::class)]
#[CoversClass(UcpSetupItemResult::class)]
class UcpSetupPreparerTest extends TestCase
{
    use BuildsSetupChannelLoader;

    private const SHOP = '0191aaaaaaaa7000aaaaaaaaaaaaaaaa';
    private const OTHER_SHOP = '0191bbbbbbbb7000bbbbbbbbbbbbbbbb';
    private const HEADLESS = '0191cccccccc7000cccccccccccccccc';
    private const UNKNOWN = '0191dddddddd7000dddddddddddddddd';

    private UcpSigningKeyServiceTestTenantRepository $keys;

    protected function setUp(): void
    {
        $this->keys = new UcpSigningKeyServiceTestTenantRepository();
    }

    public function testAnUntouchedChannelGetsTheSameConfigAsUcpSetup(): void
    {
        $configs = new InMemoryUcpConfigRepository();

        $results = $this->preparer($configs)->prepare([self::SHOP], Context::createDefaultContext());

        static::assertSame(UcpSetupItemResult::STATUS_PREPARED, $results[0]->status);
        static::assertTrue($results[0]->ucpActive);
        $saved = $configs->find(self::SHOP);
        static::assertInstanceOf(UcpConfig::class, $saved);
        static::assertTrue($saved->active);
        static::assertSame('listed', $saved->platformPolicy);
        static::assertSame('strict', $saved->signaturePolicy);
        static::assertTrue($saved->idempotencyRequired);
        static::assertSame([], $saved->platformAllowlist);
        static::assertSame([], $saved->agentAllowlist);
        static::assertSame([], $saved->remoteProfileAllowlist);
        static::assertSame(['catalog', 'cart', 'discount', 'checkout', 'order'], $saved->enabledCapabilities);
        static::assertCount(1, $this->keys->allManagedForTenant(self::SHOP), 'Activation leaves a signing key behind.');
    }

    public function testAChannelTheMerchantTunedIsOnlySwitchedOn(): void
    {
        $configs = new InMemoryUcpConfigRepository([
            self::SHOP => UcpConfig::fromArray(['platformPolicy' => 'all', 'signaturePolicy' => 'log', 'enabledCapabilities' => ['catalog'], 'agentAllowlist' => ['agent.example']]),
        ]);

        $results = $this->preparer($configs)->prepare([self::SHOP], Context::createDefaultContext());

        static::assertSame(UcpSetupItemResult::STATUS_PREPARED, $results[0]->status);
        static::assertContains(['severity' => 'info', 'code' => 'existing_settings_kept'], $results[0]->findings);
        $saved = $configs->find(self::SHOP);
        static::assertInstanceOf(UcpConfig::class, $saved);
        static::assertTrue($saved->active);
        static::assertSame('all', $saved->platformPolicy);
        static::assertSame('log', $saved->signaturePolicy);
        static::assertSame(['catalog'], $saved->enabledCapabilities);
        static::assertSame(['agent.example'], $saved->agentAllowlist);
    }

    public function testAnActiveChannelIsLeftAsItIs(): void
    {
        $active = UcpConfig::fromArray(['active' => true, 'platformPolicy' => 'all', 'enabledCapabilities' => ['catalog']]);
        $configs = new InMemoryUcpConfigRepository([self::SHOP => $active]);

        $results = $this->preparer($configs)->prepare([self::SHOP], Context::createDefaultContext());

        static::assertSame(UcpSetupItemResult::STATUS_ALREADY_ACTIVE, $results[0]->status);
        static::assertEquals($active, $configs->find(self::SHOP));
    }

    public function testIdsTheWizardMustNotTouchAreRejectedWithoutWriting(): void
    {
        $configs = $this->createMock(UcpConfigRepositoryInterface::class);
        $configs->expects(static::never())->method('save');

        $results = $this->preparer($configs)->prepare([self::HEADLESS, self::UNKNOWN], Context::createDefaultContext());

        static::assertSame([
            ['salesChannelId' => self::HEADLESS, 'status' => 'failed', 'ucpActive' => null, 'findings' => [['severity' => 'error', 'code' => 'not_eligible']]],
            ['salesChannelId' => self::UNKNOWN, 'status' => 'failed', 'ucpActive' => null, 'findings' => [['severity' => 'error', 'code' => 'not_found']]],
        ], array_map(static fn (UcpSetupItemResult $result): array => $result->jsonSerialize(), $results));
    }

    public function testOneChannelFailingDoesNotStopTheNext(): void
    {
        /** @var array<string, UcpConfig> $stored */
        $stored = [];
        $configs = $this->createMock(UcpConfigRepositoryInterface::class);
        $configs->method('find')->willReturnCallback(static function (string $id) use (&$stored): ?UcpConfig {
            return $stored[$id] ?? null;
        });
        $configs->method('save')->willReturnCallback(static function (string $id, UcpConfig $config) use (&$stored): void {
            if (self::SHOP === $id) {
                throw new \RuntimeException('Database went away.');
            }
            $stored[$id] = $config;
        });

        $results = $this->preparer($configs)->prepare([self::SHOP, self::OTHER_SHOP], Context::createDefaultContext());

        static::assertSame(UcpSetupItemResult::STATUS_FAILED, $results[0]->status);
        static::assertFalse($results[0]->ucpActive, 'The failed channel reports that UCP stayed off.');
        static::assertSame([['severity' => 'error', 'code' => 'prepare_failed']], $results[0]->findings);
        static::assertSame(UcpSetupItemResult::STATUS_PREPARED, $results[1]->status);
        static::assertTrue($stored[self::OTHER_SHOP]->active);
    }

    public function testValidatorFindingsAndChannelNotesTravelWithTheResult(): void
    {
        $preparer = $this->preparer(new InMemoryUcpConfigRepository(), [
            ['id' => self::SHOP, 'name' => 'Shop', 'active' => false, 'domains' => []],
        ]);

        $result = $preparer->prepare([self::SHOP], Context::createDefaultContext())[0];

        static::assertSame(UcpSetupItemResult::STATUS_PREPARED, $result->status);
        static::assertTrue($result->hasWarnings());
        static::assertSame(['sales_channel_inactive', 'no_storefront_domain'], array_column($result->findings, 'code'));
    }

    /**
     * @param list<array{id: string, name: string, active?: bool, maintenance?: bool, domains?: list<string>, type?: SalesChannelTypeClassification}>|null $channels
     */
    private function preparer(UcpConfigRepositoryInterface $configs, ?array $channels = null): UcpSetupPreparer
    {
        $signingKeys = new UcpSigningKeyService($this->keys, new UcpSigningKeyServiceTestSigningKeyManager());

        return new UcpSetupPreparer(
            $this->setupChannelLoader($channels ?? [
                ['id' => self::SHOP, 'name' => 'Shop'],
                ['id' => self::OTHER_SHOP, 'name' => 'Other shop'],
                ['id' => self::HEADLESS, 'name' => 'Headless', 'type' => SalesChannelTypeClassification::Headless],
            ]),
            new UcpConfigService($configs, $this->createStub(LegacyConfigStoreInterface::class), null, $signingKeys),
            $signingKeys,
            new UcpConfigValidator(),
        );
    }
}
