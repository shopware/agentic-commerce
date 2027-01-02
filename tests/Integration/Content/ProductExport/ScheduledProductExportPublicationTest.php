<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Integration\Content\ProductExport;

use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\ScheduledTask\ProductExportPartialGeneration;
use Shopware\Core\Content\ProductExport\ScheduledTask\ProductExportPartialGenerationHandler;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Swag\AgenticCommerce\Content\ProductExport\Service\ValidatingProductExportFileHandler;
use Swag\AgenticCommerce\Tests\Unit\Content\ProductExport\AdminTemplateModuleTrait;

/**
 * Runs core's scheduled export handler with the shipped Google template: a regeneration whose rows
 * are all skipped must keep the previously published feed.
 *
 * @internal
 */
final class ScheduledProductExportPublicationTest extends TestCase
{
    use AdminTemplateModuleTrait;
    use IntegrationTestBehaviour;

    private const TEMPLATE_DIR = __DIR__
        .'/../../../../src/Resources/app/administration/src/extension/sw-sales-channel'
        .'/agentic-product-export-templates/google';

    private Context $context;

    private string $productId;

    private string $productExportId;

    private string $fileName;

    private string $storefrontId;

    private string $coverId;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
        $this->storefrontId = $this->storefrontSalesChannelId();
        $this->productId = Uuid::randomHex();
        $this->coverId = Uuid::randomHex();
        $this->productExportId = Uuid::randomHex();
        $this->fileName = 'google-'.$this->productExportId.'.xml';

        $this->createProduct();
        $this->createGoogleExport($this->createProductStream());
    }

    protected function tearDown(): void
    {
        $fileSystem = $this->fileSystem();
        $path = $this->filePath();
        foreach ([$path, $path.'.partial'] as $file) {
            if ($fileSystem->fileExists($file)) {
                $fileSystem->delete($file);
            }
        }
    }

    public function testTheFileHandlerIsDecorated(): void
    {
        static::assertInstanceOf(
            ValidatingProductExportFileHandler::class,
            $this->getContainer()->get('Shopware\\Core\\Content\\ProductExport\\Service\\ProductExportFileHandler'),
        );
    }

    public function testARegenerationWithoutItemsKeepsThePreviousFeedAndRecoversOnceTheDataIsFixed(): void
    {
        $this->runScheduledGeneration();
        $published = $this->publishedFeed();
        static::assertSame(1, substr_count($published, '<item>'), $published);
        static::assertStringContainsString('Feed product', $published);

        $this->updateProduct(['coverId' => null]);
        $this->runScheduledGeneration();

        if ($this->coreDeletesThePublishedFileWhenARunStarts()) {
            static::assertFalse($this->fileSystem()->fileExists($this->filePath()), 'An item-less feed was published.');
        } else {
            static::assertSame($published, $this->publishedFeed());
        }
        static::assertFalse($this->productExport()->getIsRunning());
        static::assertGreaterThan(new \DateTimeImmutable('2000-01-02'), $this->generatedAt(), 'The scheduled run did not reach finalization.');

        $this->updateProduct(['coverId' => $this->coverId, 'name' => 'Renamed feed product']);
        $this->runScheduledGeneration();

        $recovered = $this->publishedFeed();
        static::assertSame(1, substr_count($recovered, '<item>'), $recovered);
        static::assertStringContainsString('Renamed feed product', $recovered);
    }

    private function runScheduledGeneration(): void
    {
        $this->connection()->executeStatement(
            'UPDATE product_export SET generated_at = :past, is_running = 0 WHERE id = :id',
            ['past' => '2000-01-01 00:00:00.000', 'id' => Uuid::fromHexToBytes($this->productExportId)],
        );

        $handler = $this->getContainer()->get(ProductExportPartialGenerationHandler::class);
        \assert($handler instanceof ProductExportPartialGenerationHandler);
        $handler(new ProductExportPartialGeneration($this->productExportId, $this->storefrontId));
    }

    private function storefrontSalesChannelId(): string
    {
        /** @var EntityRepository<SalesChannelCollection> $repository */
        $repository = $this->getContainer()->get('sales_channel.repository');
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('typeId', Defaults::SALES_CHANNEL_TYPE_STOREFRONT))
            ->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('domains.id', null)]))
            ->setLimit(1);
        $id = $repository->searchIds($criteria, $this->context)->firstId();
        static::assertIsString($id, 'The test database has no storefront sales channel with a domain.');

        return $id;
    }

    /**
     * Core's ProductExportEventListener deletes the published file on the isRunning write that starts every
     * scheduled run, until 6.7.6.0 (shopware/shopware#12977) and 6.6.10.11 (backport shopware/shopware#14003).
     */
    private function coreDeletesThePublishedFileWhenARunStarts(): bool
    {
        $version = $this->getContainer()->getParameter('kernel.shopware_version');
        static::assertIsString($version);

        if (version_compare($version, '6.7.0.0', '>=')) {
            return version_compare($version, '6.7.6.0', '<');
        }

        return version_compare($version, '6.6.10.11', '<');
    }

    private function publishedFeed(): string
    {
        return $this->fileSystem()->read($this->filePath());
    }

    private function fileSystem(): FilesystemOperator
    {
        $fileSystem = $this->getContainer()->get('shopware.filesystem.private');
        \assert($fileSystem instanceof FilesystemOperator);

        return $fileSystem;
    }

    private function connection(): Connection
    {
        $connection = $this->getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);

        return $connection;
    }

    private function filePath(): string
    {
        $fileHandler = $this->getContainer()->get('Shopware\\Core\\Content\\ProductExport\\Service\\ProductExportFileHandler');
        \assert($fileHandler instanceof ProductExportFileHandlerInterface);

        return $fileHandler->getFilePath($this->productExport());
    }

    private function generatedAt(): \DateTimeInterface
    {
        $generatedAt = $this->productExport()->getGeneratedAt();
        static::assertNotNull($generatedAt);

        return $generatedAt;
    }

    private function productExport(): ProductExportEntity
    {
        /** @var EntityRepository<ProductExportCollection> $repository */
        $repository = $this->getContainer()->get('product_export.repository');
        $productExport = $repository->search(new Criteria([$this->productExportId]), $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        return $productExport;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function updateProduct(array $data): void
    {
        /** @var EntityRepository<ProductCollection> $repository */
        $repository = $this->getContainer()->get('product.repository');
        $repository->update([['id' => $this->productId, ...$data]], $this->context);
    }

    private function createProduct(): void
    {
        /** @var EntityRepository<ProductCollection> $repository */
        $repository = $this->getContainer()->get('product.repository');
        $repository->create([[
            'id' => $this->productId,
            'productNumber' => 'FEED-'.$this->productId,
            'stock' => 5,
            'active' => true,
            'name' => 'Feed product',
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 9, 'linked' => false]],
            'manufacturer' => ['name' => 'Acme'],
            'tax' => ['taxRate' => 19, 'name' => 'Feed tax'],
            'cover' => ['id' => $this->coverId, 'media' => $this->coverMedia()],
            'visibilities' => [
                ['salesChannelId' => $this->storefrontId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
            ],
        ]], $this->context);
    }

    /**
     * @return array<string, string>
     */
    private function coverMedia(): array
    {
        $media = [
            'fileName' => 'feed-cover-'.$this->productId,
            'fileExtension' => 'jpg',
            'mimeType' => 'image/jpeg',
        ];

        // 6.6 builds media URLs from the stored path; 6.5 has no path field.
        $mediaDefinition = $this->getContainer()->get(MediaDefinition::class);
        \assert($mediaDefinition instanceof MediaDefinition);
        if ($mediaDefinition->getFields()->has('path')) {
            $media['path'] = 'media/feed/feed-cover-'.$this->productId.'.jpg';
        }

        return $media;
    }

    private function createProductStream(): string
    {
        $streamId = Uuid::randomHex();
        $filter = json_encode([['type' => 'equalsAny', 'field' => 'product.id', 'value' => $this->productId]], \JSON_THROW_ON_ERROR);

        $this->connection()->executeStatement(
            'INSERT INTO product_stream (id, api_filter, invalid, created_at) VALUES (:id, :filter, 0, NOW(3))',
            ['id' => Uuid::fromHexToBytes($streamId), 'filter' => $filter],
        );

        return $streamId;
    }

    private function createGoogleExport(string $streamId): void
    {
        /** @var EntityRepository<SalesChannelDomainCollection> $domainRepository */
        $domainRepository = $this->getContainer()->get('sales_channel_domain.repository');
        $domainId = $domainRepository->searchIds(
            (new Criteria())->addFilter(new EqualsFilter('salesChannelId', $this->storefrontId))->setLimit(1),
            $this->context,
        )->firstId();
        static::assertIsString($domainId);

        /** @var EntityRepository<ProductExportCollection> $repository */
        $repository = $this->getContainer()->get('product_export.repository');
        $repository->create([[
            'id' => $this->productExportId,
            'fileName' => $this->fileName,
            'accessKey' => Uuid::randomHex(),
            'encoding' => ProductExportEntity::ENCODING_UTF8,
            'fileFormat' => ProductExportEntity::FILE_FORMAT_XML,
            'provider' => 'google',
            'includeVariants' => false,
            'generateByCronjob' => true,
            'interval' => 86400,
            'headerTemplate' => trim($this->readTemplateModule(self::TEMPLATE_DIR.'/header.xml.twig.js')),
            'bodyTemplate' => $this->readTemplateModule(self::TEMPLATE_DIR.'/body.xml.twig.js'),
            'footerTemplate' => trim($this->readTemplateModule(self::TEMPLATE_DIR.'/footer.xml.twig.js')),
            'productStreamId' => $streamId,
            'storefrontSalesChannelId' => $this->storefrontId,
            'salesChannelId' => $this->storefrontId,
            'salesChannelDomainId' => $domainId,
            'currencyId' => Defaults::CURRENCY,
        ]], $this->context);
    }
}
