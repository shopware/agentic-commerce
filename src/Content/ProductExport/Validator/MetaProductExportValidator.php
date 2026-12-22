<?php

declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\AgenticCommerce\Content\ProductExport\Validator;

use Shopware\Core\Content\ProductExport\Error\ErrorCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Content\ProductExport\Error\ProviderValidationError;

/**
 * Checks only what the shipped template controls. Any error aborts the whole file, so a
 * data-quality issue in one product must surface in Meta's diagnostics, not take the feed offline.
 *
 * @internal
 */
#[Package('discovery')]
class MetaProductExportValidator extends AbstractProviderValidator
{
    private const GOOGLE_NAMESPACE = 'http://base.google.com/ns/1.0';

    /**
     * @var list<string>
     */
    private const ALLOWED_AVAILABILITY_VALUES = [
        'in stock',
        'out of stock',
        'preorder',
    ];

    /**
     * @var list<string>
     */
    private const REQUIRED_FIELDS = [
        'id',
        'availability',
        'price',
    ];

    protected function getProviderTechnicalName(): string
    {
        return 'meta';
    }

    protected function validateProviderExport(ProductExportEntity $productExportEntity, string $productExportContent, ErrorCollection $errors): void
    {
        if (ProductExportEntity::FILE_FORMAT_XML !== $productExportEntity->getFileFormat()) {
            $errors->add($this->error($productExportEntity, 'file_format', 'Meta product exports must use the "xml" file format.'));

            return;
        }

        if ('' === trim($productExportContent)) {
            $errors->add($this->invalidXmlError($productExportEntity));

            return;
        }

        $previous = libxml_use_internal_errors(true);
        $reader = new \XMLReader();

        if (false === $reader->XML($productExportContent, null, \LIBXML_NONET)) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $errors->add($this->invalidXmlError($productExportEntity));

            return;
        }

        $itemErrors = new ErrorCollection();
        $itemCount = 0;
        $continue = $reader->read();

        while ($continue) {
            if (\XMLReader::ELEMENT === $reader->nodeType && 'item' === $reader->localName && '' === $reader->namespaceURI) {
                ++$itemCount;
                $node = $reader->expand(new \DOMDocument());

                if (false !== $node) {
                    $item = simplexml_import_dom($node);

                    if ($item instanceof \SimpleXMLElement) {
                        $this->validateItem($productExportEntity, $item, $itemCount, $itemErrors);
                    }
                }

                $continue = $reader->next();

                continue;
            }

            $continue = $reader->read();
        }

        $reader->close();
        $libxmlErrors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ([] !== $libxmlErrors) {
            $errors->add($this->invalidXmlError($productExportEntity));

            return;
        }

        // Meta deletes every catalog item missing from a scheduled replace feed.
        if (0 === $itemCount) {
            $errors->add($this->error($productExportEntity, 'item', 'The Meta feed must contain at least one <item> element.'));

            return;
        }

        foreach ($itemErrors as $itemError) {
            $errors->add($itemError);
        }
    }

    private function validateItem(ProductExportEntity $productExportEntity, \SimpleXMLElement $item, int $line, ErrorCollection $errors): void
    {
        $fields = $item->children(self::GOOGLE_NAMESPACE);

        foreach (self::REQUIRED_FIELDS as $field) {
            if ('' === trim((string) ($fields->{$field} ?? ''))) {
                $errors->add($this->error($productExportEntity, $field, \sprintf('The required field "g:%s" is missing or empty.', $field), $line));
            }
        }

        $availability = trim((string) ($fields->availability ?? ''));
        if ('' !== $availability && !\in_array($availability, self::ALLOWED_AVAILABILITY_VALUES, true)) {
            $errors->add($this->error(
                $productExportEntity,
                'availability',
                'The field "g:availability" must be one of: in stock, out of stock, preorder.',
                $line
            ));
        }

        foreach (['price', 'sale_price'] as $priceField) {
            $price = trim((string) ($fields->{$priceField} ?? ''));
            if ('' !== $price && 1 !== preg_match('/^\d+(?:\.\d+)? [A-Z]{3}$/', $price)) {
                $errors->add($this->error(
                    $productExportEntity,
                    $priceField,
                    \sprintf('The field "g:%s" must be formatted as "<number> <ISO-4217>".', $priceField),
                    $line
                ));
            }
        }
    }

    private function invalidXmlError(ProductExportEntity $productExportEntity): ProviderValidationError
    {
        return $this->error($productExportEntity, 'xml', 'The Meta feed must be valid XML.');
    }

    private function error(ProductExportEntity $productExportEntity, string $field, string $message, ?int $line = null): ProviderValidationError
    {
        return new ProviderValidationError(
            $productExportEntity->getId(),
            $this->getProviderTechnicalName(),
            $field,
            $message,
            $line
        );
    }
}
