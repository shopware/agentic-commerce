<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\Aggregate\ProductMedia\ProductMediaEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareProductMapper;
use Ucp\Sdk\Domain\Common\Media;

/** @internal */
final class ShopwareProductMapperTest extends TestCase
{
    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');

        $this->context = $this->createMock(SalesChannelContext::class);
        $this->context->method('getCurrency')->willReturn($currency);
    }

    #[Test]
    public function testTheCoverImageIsTheProductAndVariantMedia(): void
    {
        $media = new MediaEntity();
        $media->setId('media-id');
        $media->setUrl('https://shop.test/media/shirt.jpg');
        $cover = new ProductMediaEntity();
        $cover->setId('cover-id');
        $cover->setMedia($media);

        $shopwareProduct = $this->product();
        $shopwareProduct->setCover($cover);

        $product = (new ShopwareProductMapper())->toProduct($shopwareProduct, $this->context);

        self::assertEquals([new Media('image', 'https://shop.test/media/shirt.jpg')], $product->media);
        self::assertEquals($product->media, $product->variants[0]->media);
    }

    #[Test]
    public function testAProductWithoutACoverHasNoMedia(): void
    {
        $product = (new ShopwareProductMapper())->toProduct($this->product(), $this->context);

        self::assertSame([], $product->media);
    }

    /**
     * The Shopware row is already the buyable unit, so the variant an agent puts in a cart has
     * the product's own id.
     */
    #[Test]
    public function testAProductIsItsOwnSingleVariant(): void
    {
        $product = (new ShopwareProductMapper())->toProduct($this->product(), $this->context);

        self::assertCount(1, $product->variants);
        self::assertSame('product-id', $product->variants[0]->id);
        self::assertSame('Nice Shirt', $product->variants[0]->title);
        self::assertSame([], $product->variants[0]->inputs, 'inputs belong to lookup answers only');
    }

    private function product(): SalesChannelProductEntity
    {
        $product = new SalesChannelProductEntity();
        $product->setId('product-id');
        $product->setName('Nice Shirt');
        $product->setCalculatedPrice(new CalculatedPrice(10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        return $product;
    }
}
