<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Integration\Ucp\Setup;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\AgenticCommerce\System\SalesChannel\SalesChannelTypeResolver;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupChannel;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupChannelLoader;

/**
 * Proves the partial DAL read returns name, flags and domains on every supported core line.
 *
 * @internal
 */
final class UcpSetupChannelLoaderTest extends TestCase
{
    private Connection $connection;

    private UcpSetupChannelLoader $loader;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->connection->beginTransaction();

        $container = KernelLifecycleManager::getKernel()->getContainer();
        $repository = $container->get('sales_channel.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);
        $this->loader = new UcpSetupChannelLoader($repository, new SalesChannelTypeResolver($repository));
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
    }

    public function testItLoadsStorefrontChannelsWithTheFieldsTheWizardNeeds(): void
    {
        $storefrontId = $this->createSalesChannel(Defaults::SALES_CHANNEL_TYPE_STOREFRONT, 'Wizard storefront', active: false, maintenance: true);
        $this->addDomain($storefrontId, 'http://wizard-setup.test/de');
        $comparisonId = $this->createSalesChannel(Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON, 'Wizard feed', active: true, maintenance: false);
        $headlessId = $this->createSalesChannel(Defaults::SALES_CHANNEL_TYPE_API, 'Wizard headless', active: true, maintenance: false);

        $channels = $this->loader->storefrontChannels(Context::createDefaultContext(), [$storefrontId, $comparisonId, $headlessId]);

        static::assertSame([$storefrontId], array_keys($channels));
        $channel = $channels[$storefrontId];
        static::assertInstanceOf(UcpSetupChannel::class, $channel);
        static::assertSame('Wizard storefront', $channel->name);
        static::assertFalse($channel->active);
        static::assertTrue($channel->maintenance);
        static::assertSame([['url' => 'http://wizard-setup.test/de']], $channel->domains);
    }

    public function testItTellsExistingIdsFromUnknownOnes(): void
    {
        $comparisonId = $this->createSalesChannel(Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON, 'Wizard feed', active: true, maintenance: false);
        $unknownId = Uuid::randomHex();

        static::assertSame([$comparisonId], $this->loader->existingIds([$comparisonId, $unknownId], Context::createDefaultContext()));
    }

    private function createSalesChannel(string $typeId, string $name, bool $active, bool $maintenance): string
    {
        $template = $this->connection->fetchAssociative('SELECT * FROM sales_channel LIMIT 1');
        static::assertIsArray($template, 'The test database must have a sales channel.');
        $id = Uuid::randomHex();
        $template['id'] = Uuid::fromHexToBytes($id);
        $template['type_id'] = Uuid::fromHexToBytes($typeId);
        $template['access_key'] = Uuid::randomHex();
        $template['active'] = (int) $active;
        $template['maintenance'] = (int) $maintenance;
        $this->connection->insert('sales_channel', $template);

        $translation = $this->connection->fetchAssociative(
            'SELECT * FROM sales_channel_translation WHERE language_id = :language LIMIT 1',
            ['language' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)],
        );
        static::assertIsArray($translation, 'The test database must have a sales channel translation.');
        $translation['sales_channel_id'] = Uuid::fromHexToBytes($id);
        $translation['name'] = $name;
        $this->connection->insert('sales_channel_translation', $translation);

        return $id;
    }

    private function addDomain(string $salesChannelId, string $url): void
    {
        $domain = $this->connection->fetchAssociative('SELECT * FROM sales_channel_domain LIMIT 1');
        static::assertIsArray($domain, 'The test database must have a sales channel domain.');
        $domain['id'] = Uuid::randomBytes();
        $domain['sales_channel_id'] = Uuid::fromHexToBytes($salesChannelId);
        $domain['url'] = $url;
        $this->connection->insert('sales_channel_domain', $domain);
    }
}
