<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Ucp\Sdk\Domain\Catalog\InputCorrelation;
use Ucp\Sdk\Domain\Catalog\Product;
use Ucp\Sdk\Domain\Catalog\ProductVariant;
use Ucp\Sdk\Domain\Common\Description;
use Ucp\Sdk\Domain\Common\Media;
use Ucp\Sdk\Domain\Common\Money;

/**
 * Maps a Shopware product to a UCP product.
 *
 * A Shopware product row is already the buyable unit -- a variant, or a product without variants
 * -- so it becomes a UCP product with exactly one variant of the same id. That id is what a cart
 * line item names.
 *
 * @internal
 */
#[Package('inventory')]
final class ShopwareProductMapper
{
    /**
     * @param list<InputCorrelation> $inputs the lookup ids this product answers; lookup only
     */
    public function toProduct(ProductEntity $product, SalesChannelContext $context, array $inputs = []): Product
    {
        $name = $product->getTranslation('name');
        if (!\is_string($name) || '' === $name) {
            $name = $product->getName() ?: $product->getProductNumber() ?: $product->getId();
        }

        $title = $this->withVariantOptions($name, $product);
        // A description is required on the wire; a product without one is described by its title.
        $description = Description::plain($this->plainDescription($product) ?? $title);
        $currency = $context->getCurrency()->getIsoCode();
        $price = $product instanceof SalesChannelProductEntity ? $product->getCalculatedPrice()->getUnitPrice() : 0.0;

        $imageUrl = $product->getCover()?->getMedia()?->getUrl();
        $media = \is_string($imageUrl) && '' !== $imageUrl ? [new Media('image', $imageUrl)] : [];

        // Positional, as everywhere else this plugin builds an SDK object: named arguments would
        // make the SDK's parameter names part of what the exact version pin has to hold still.
        $variant = new ProductVariant(
            $product->getId(),
            $title,
            $description,
            new Money(MinorUnits::fromMajorUnits($price, $currency), $currency),
            null,
            [],
            null,
            null,
            [],
            null,
            null,
            null,
            null,
            [],
            $media,
            null,
            [],
            [],
            null,
            $inputs,
        );

        return new Product($product->getId(), $title, $description, [$variant], null, null, [], $media);
    }

    /**
     * Appends the options that distinguish this variant from its siblings.
     *
     * Variants inherit the parent's name, so a catalog of them is a list of identical titles an
     * agent cannot choose between. `variation` is the runtime field `ProductSubscriber` builds
     * from `options.group`, the same data the storefront prints next to a variant.
     */
    private function withVariantOptions(string $name, ProductEntity $product): string
    {
        $pairs = [];
        foreach ($product->getVariation() as $entry) {
            $group = $entry['group'] ?? null;
            $option = $entry['option'] ?? null;
            if (!\is_string($group) || !\is_string($option) || '' === trim($group) || '' === trim($option)) {
                continue;
            }

            $pairs[] = \sprintf('%s: %s', trim($group), trim($option));
        }

        return [] === $pairs ? $name : \sprintf('%s (%s)', $name, implode(', ', $pairs));
    }

    /**
     * Extracts a plain-text product description, translation-aware and stripped of the
     * storefront HTML, so agents receive readable copy rather than markup. Returns null
     * when the product has no description.
     */
    private function plainDescription(ProductEntity $product): ?string
    {
        $description = $product->getTranslation('description');
        if (!\is_string($description) || '' === $description) {
            $description = $product->getDescription();
        }

        if (!\is_string($description) || '' === $description) {
            return null;
        }

        $plain = html_entity_decode(strip_tags($description), \ENT_QUOTES | \ENT_HTML5);
        $plain = trim(preg_replace('/\s+/', ' ', $plain) ?? $plain);

        return '' !== $plain ? $plain : null;
    }
}
