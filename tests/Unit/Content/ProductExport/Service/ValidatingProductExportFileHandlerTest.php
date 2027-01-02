<?php

declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\AgenticCommerce\Tests\Unit\Content\ProductExport\Service;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Content\ProductExport\Service\ProductExportValidator;
use Shopware\Core\Content\ProductExport\Service\ProductExportValidatorInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\AgenticCommerce\Content\ProductExport\Service\ValidatingProductExportFileHandler;
use Swag\AgenticCommerce\Content\ProductExport\Validator\GoogleProductExportValidator;
use Swag\AgenticCommerce\Content\ProductExport\Validator\JsonlRowParser;

/**
 * @internal
 */
#[CoversClass(ValidatingProductExportFileHandler::class)]
class ValidatingProductExportFileHandlerTest extends TestCase
{
    private const PARTIAL = 'export/google.xml.partial';
    private const FINAL = 'export/google.xml';
    private const HEADER = '<?xml version="1.0" encoding="UTF-8" ?><rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>';
    private const FOOTER = '</channel></rss>';
    private const ITEM = '<item><g:id>SKU-1</g:id><title>Example</title><link>https://example.com/p</link>'
        .'<g:image_link>https://example.com/i.jpg</g:image_link><g:availability>in_stock</g:availability>'
        .'<g:condition>new</g:condition><g:price>10.99 EUR</g:price><g:brand>ACME</g:brand><g:mpn>SKU-1</g:mpn></item>';

    private Filesystem $fileSystem;

    private ProductExportFileHandlerInterface&MockObject $inner;

    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->fileSystem = new Filesystem(new InMemoryFilesystemAdapter());
        $this->fileSystem->write(self::FINAL, 'previous valid feed');
        $this->inner = $this->createMock(ProductExportFileHandlerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testAValidFeedIsPublishedByCore(): void
    {
        $this->fileSystem->write(self::PARTIAL, self::ITEM);
        $this->logger->expects(static::never())->method('error');
        $this->inner->expects(static::once())
            ->method('finalizePartialProductExport')
            ->with(self::PARTIAL, self::FINAL, self::HEADER, self::FOOTER)
            ->willReturn(true);

        static::assertTrue($this->createHandler('google')->finalizePartialProductExport(self::PARTIAL, self::FINAL, self::HEADER, self::FOOTER));
    }

    public function testAFeedWithoutItemsKeepsThePreviousFileAndClearsTheRunForCore(): void
    {
        $this->fileSystem->write(self::PARTIAL, "\n\n");
        $this->inner->expects(static::never())->method('finalizePartialProductExport');
        $this->logger->expects(static::once())
            ->method('error')
            ->with(
                static::stringContains('failed validation'),
                static::callback(static fn (array $context): bool => 'google' === $context['provider'] && 1 === $context['errorCount']),
            );

        static::assertTrue($this->createHandler('google')->finalizePartialProductExport(self::PARTIAL, self::FINAL, self::HEADER, self::FOOTER));
        static::assertSame('previous valid feed', $this->fileSystem->read(self::FINAL));
        static::assertFalse($this->fileSystem->fileExists(self::PARTIAL));
    }

    public function testAFeedWithAnInvalidRowIsNotPublished(): void
    {
        $this->fileSystem->write(self::PARTIAL, self::ITEM.str_replace('10.99 EUR', '10,99', self::ITEM));
        $this->inner->expects(static::never())->method('finalizePartialProductExport');
        $this->logger->expects(static::once())->method('error');

        static::assertTrue($this->createHandler('google')->finalizePartialProductExport(self::PARTIAL, self::FINAL, self::HEADER, self::FOOTER));
        static::assertSame('previous valid feed', $this->fileSystem->read(self::FINAL));
    }

    public function testAComparisonExportWithoutProviderIsNotValidated(): void
    {
        $this->fileSystem->write(self::PARTIAL, '');
        $validator = $this->createMock(ProductExportValidatorInterface::class);
        $validator->expects(static::never())->method('validate');
        $this->inner->expects(static::once())->method('finalizePartialProductExport')->willReturn(true);

        static::assertTrue($this->createHandler(null, $validator)->finalizePartialProductExport(self::PARTIAL, self::FINAL, self::HEADER, self::FOOTER));
    }

    public function testAMissingPartialIsLeftToCore(): void
    {
        $this->inner->expects(static::once())->method('finalizePartialProductExport')->willReturn(false);

        static::assertFalse($this->createHandler('google')->finalizePartialProductExport(self::PARTIAL, self::FINAL, self::HEADER, self::FOOTER));
    }

    public function testAPathOutsideTheExportDirectoryIsLeftToCore(): void
    {
        $this->fileSystem->write('elsewhere/google.xml.partial', '');
        $this->inner->expects(static::once())->method('finalizePartialProductExport')->willReturn(true);

        static::assertTrue($this->createHandler('google')->finalizePartialProductExport('elsewhere/google.xml.partial', 'elsewhere/google.xml', self::HEADER, self::FOOTER));
    }

    private function createHandler(?string $provider, ?ProductExportValidatorInterface $validator = null): ValidatingProductExportFileHandler
    {
        $productExport = new ProductExportEntity();
        $productExport->setId(Uuid::randomHex());
        $productExport->setFileName('google.xml');
        $productExport->setFileFormat(ProductExportEntity::FILE_FORMAT_XML);
        if (null !== $provider) {
            $productExport->assign(['provider' => $provider]);
        }

        /** @var StaticEntityRepository<ProductExportCollection> $repository */
        $repository = new StaticEntityRepository([new ProductExportCollection([$productExport])]);

        return new ValidatingProductExportFileHandler(
            $this->inner,
            $this->fileSystem,
            $repository,
            $validator ?? new ProductExportValidator([new GoogleProductExportValidator(new JsonlRowParser())]),
            $this->logger,
            'export',
        );
    }
}
