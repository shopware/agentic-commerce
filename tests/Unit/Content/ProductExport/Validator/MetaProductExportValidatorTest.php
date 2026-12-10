<?php

declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\AgenticCommerce\Tests\Unit\Content\ProductExport\Validator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\Error\ErrorCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\AgenticCommerce\Content\ProductExport\Error\ProviderValidationError;
use Swag\AgenticCommerce\Content\ProductExport\Validator\JsonlRowParser;
use Swag\AgenticCommerce\Content\ProductExport\Validator\MetaProductExportValidator;
use Swag\AgenticCommerce\SwagAgenticCommerce;

/**
 * @internal
 */
#[CoversClass(MetaProductExportValidator::class)]
class MetaProductExportValidatorTest extends TestCase
{
    public function testValidateDoesNothingForOtherProviders(): void
    {
        $errors = new ErrorCollection();

        $this->createValidator()->validate($this->createProductExportEntity('google'), 'not-xml', $errors);

        static::assertCount(0, $errors);
    }

    public function testValidateAddsErrorWhenFileFormatIsNotXml(): void
    {
        $entity = $this->createProductExportEntity();
        $entity->setFileFormat(SwagAgenticCommerce::FILE_FORMAT_JSONL);

        static::assertSame(['file_format'], $this->rejectedFields($entity, ''));
    }

    public function testValidateAddsErrorForMalformedXml(): void
    {
        static::assertSame(['xml'], $this->rejectedFields($this->createProductExportEntity(), '<not-xml'));
        static::assertSame(['xml'], $this->rejectedFields(
            $this->createProductExportEntity(),
            $this->wrapItems('<item><g:id>SKU-1</g:title><g:price>1.00 EUR</g:price></item>')
        ));
    }

    public function testValidateRefusesAFeedWithoutItemsBecauseMetaWouldDeleteTheWholeCatalog(): void
    {
        static::assertSame(['item'], $this->rejectedFields($this->createProductExportEntity(), $this->wrapItems('')));
    }

    public function testValidateAcceptsTheFeedTheTemplateRenders(): void
    {
        $feed = $this->wrapItems(
            $this->createItem()
            .$this->createItem(['id' => 'SKU-2', 'availability' => 'out of stock', 'sale_price' => '8.99 EUR'])
            .$this->createItem(['id' => 'SKU-3', 'availability' => 'preorder'])
        );

        static::assertSame([], $this->rejectedFields($this->createProductExportEntity(), $feed));
    }

    public function testValidateDoesNotRejectMissingOptionalData(): void
    {
        $feed = $this->wrapItems($this->createItem(['title' => null, 'condition' => null, 'brand' => null, 'image_link' => null]));

        static::assertSame([], $this->rejectedFields($this->createProductExportEntity(), $feed));
    }

    public function testValidateAddsErrorForMissingRequiredField(): void
    {
        $feed = $this->wrapItems($this->createItem(['id' => null]));

        static::assertSame(['id'], $this->rejectedFields($this->createProductExportEntity(), $feed));
    }

    public function testValidateRejectsGoogleStyleAvailability(): void
    {
        $feed = $this->wrapItems($this->createItem(['availability' => 'in_stock']));

        static::assertSame(['availability'], $this->rejectedFields($this->createProductExportEntity(), $feed));
    }

    public function testValidateAddsErrorForInvalidPriceAndSalePriceFormat(): void
    {
        $feed = $this->wrapItems($this->createItem(['price' => '10,99 €', 'sale_price' => '9.99']));

        static::assertSame(['price', 'sale_price'], $this->rejectedFields($this->createProductExportEntity(), $feed));
    }

    public function testValidateReportsTheItemPositionOfAnError(): void
    {
        $feed = $this->wrapItems($this->createItem().$this->createItem(['id' => 'SKU-2', 'price' => 'free']));

        $errors = new ErrorCollection();
        $this->createValidator()->validate($this->createProductExportEntity(), $feed, $errors);

        $error = $errors->first();
        static::assertInstanceOf(ProviderValidationError::class, $error);
        static::assertSame('meta', $error->getParameters()['provider']);
        static::assertSame(2, $error->getParameters()['line']);
    }

    /**
     * @return list<string>
     */
    private function rejectedFields(ProductExportEntity $entity, string $content): array
    {
        $errors = new ErrorCollection();
        $this->createValidator()->validate($entity, $content, $errors);

        return array_values(array_map(
            static fn (ProviderValidationError $error): string => (string) $error->getParameters()['field'],
            array_filter($errors->getElements(), static fn (mixed $error): bool => $error instanceof ProviderValidationError)
        ));
    }

    private function createProductExportEntity(string $provider = 'meta'): ProductExportEntity
    {
        $entity = new ProductExportEntity();
        $entity->setId(Uuid::randomHex());
        $entity->setFileFormat(ProductExportEntity::FILE_FORMAT_XML);
        $entity->assign(['provider' => $provider]);

        return $entity;
    }

    private function createValidator(): MetaProductExportValidator
    {
        return new MetaProductExportValidator(new JsonlRowParser());
    }

    /**
     * @param array<string, string|null> $overrides
     */
    private function createItem(array $overrides = []): string
    {
        $values = array_replace([
            'id' => 'SKU-1',
            'title' => 'Example',
            'link' => 'https://example.com/product',
            'image_link' => 'https://example.com/image.jpg',
            'availability' => 'in stock',
            'condition' => 'new',
            'price' => '10.99 EUR',
            'brand' => 'ACME',
        ], $overrides);

        $xml = '<item>';
        foreach ($values as $field => $value) {
            if (null !== $value) {
                $xml .= \sprintf('<g:%1$s>%2$s</g:%1$s>', $field, htmlspecialchars($value, \ENT_XML1));
            }
        }

        return $xml.'</item>';
    }

    private function wrapItems(string $items): string
    {
        return '<?xml version="1.0" encoding="UTF-8" ?>'
            .'<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>'
            .$items
            .'</channel></rss>';
    }
}
