<?php

declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\AgenticCommerce\Tests\Unit\Content\ProductExport;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Extension\EscaperExtension;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Renders the shipped Meta template with plain Twig, core's PCRE filter and stubbed plugin functions.
 *
 * @internal
 */
#[CoversNothing]
class MetaProductExportFeedRenderTest extends TestCase
{
    use AdminTemplateModuleTrait;

    private const TEMPLATE_DIR = __DIR__
        .'/../../../../src/Resources/app/administration/src/extension/sw-sales-channel'
        .'/agentic-product-export-templates/meta';

    private const GOOGLE_NAMESPACE = 'http://base.google.com/ns/1.0';

    /**
     * @return iterable<string, array{0: string|false}>
     */
    public static function escapeStrategyProvider(): iterable
    {
        yield 'autoescape on (html)' => ['html'];
        yield 'autoescape off' => [false];
    }

    #[DataProvider('escapeStrategyProvider')]
    public function testHeaderAndFooterRenderWellFormedXmlForHostileValues(string|false $strategy): void
    {
        $name = 'header_'.(false === $strategy ? 'raw' : $strategy);
        $twig = new Environment(new ArrayLoader([$name => trim($this->readTemplate('header.xml.twig'))]));
        $twig->getExtension(EscaperExtension::class)->setDefaultStrategy($strategy);

        $xml = $twig->render($name, [
            'productExport' => [
                'salesChannelDomain' => ['url' => 'https://shop.test/?a=1&b="2"'],
                'accessKey' => 'AC&<>',
                'fileName' => 'meta&.xml',
            ],
            'context' => ['salesChannel' => ['name' => 'Übér & Søns <"Agentic">']],
        ])."\n".trim($this->readTemplate('footer.xml.twig'));

        $dom = $this->loadXml($xml);

        static::assertSame('rss', $dom->documentElement?->nodeName);
        static::assertSame('2.0', $dom->documentElement->getAttribute('version'));
        static::assertSame('Übér & Søns <"Agentic">', $dom->getElementsByTagName('title')->item(0)?->textContent);
    }

    public function testInStockProductRendersMetaValuesAndNoGoogleOnlyElements(): void
    {
        $item = $this->renderItem();

        static::assertSame(['SW-1'], $item['g:id']);
        static::assertSame(['Test Product'], $item['g:title']);
        static::assertSame(['A product'], $item['g:description']);
        static::assertSame(['https://shop.test/detail/PROD-1?referringSalesChannel=sc-123'], $item['g:link']);
        static::assertSame(['in stock'], $item['g:availability']);
        static::assertSame(['new'], $item['g:condition']);
        static::assertSame(['9.99 EUR'], $item['g:price']);
        static::assertSame(['Acme Brand'], $item['g:brand']);
        static::assertSame(['4006381333931'], $item['g:gtin']);
        static::assertSame(['1.5 kg'], $item['g:shipping_weight']);

        foreach (['g:canonical_link', 'g:product_detail', 'g:unit_pricing_measure', 'g:product_weight', 'g:size_system', 'g:shipping', 'g:identifier_exists', 'g:item_group_id', 'g:sale_price', 'native_commerce', 'checkout_url', 'product_disclosures'] as $absent) {
            static::assertArrayNotHasKey($absent, $item);
        }
    }

    public function testSoldOutProductStaysInTheFeedAsOutOfStock(): void
    {
        $item = $this->renderItem(['available' => false, 'restockTime' => 5]);

        static::assertSame(['out of stock'], $item['g:availability']);
    }

    public function testProductWithoutCoverIsLeftOut(): void
    {
        static::assertSame('', trim($this->renderBody(['cover' => null])));
    }

    public function testListPriceBecomesPriceAndSellingPriceBecomesSalePrice(): void
    {
        $item = $this->renderItem(['calculatedPrice' => ['unitPrice' => 44.99, 'listPrice' => ['price' => 59.99]]]);

        static::assertSame(['59.99 EUR'], $item['g:price']);
        static::assertSame(['44.99 EUR'], $item['g:sale_price']);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function listPriceWithoutDiscountProvider(): iterable
    {
        yield 'list price below the selling price' => [['price' => 15.0]];
        yield 'list price equal to the selling price' => [['price' => 20.0]];
    }

    /**
     * @param array<string, mixed> $listPrice
     */
    #[DataProvider('listPriceWithoutDiscountProvider')]
    public function testAListPriceThatIsNoDiscountLeavesTheSellingPriceAsPrice(array $listPrice): void
    {
        $item = $this->renderItem(['calculatedPrice' => ['unitPrice' => 20.0, 'listPrice' => $listPrice]]);

        static::assertSame(['20.00 EUR'], $item['g:price']);
        static::assertArrayNotHasKey('g:sale_price', $item);
    }

    public function testGraduatedPricesUseTheSingleUnitTier(): void
    {
        $item = $this->renderItem(['calculatedPrices' => [
            'count' => 2,
            'first' => ['unitPrice' => 12.5],
            'last' => ['unitPrice' => 9.0],
        ]]);

        static::assertSame(['12.50 EUR'], $item['g:price']);
    }

    public function testDescriptionIsPlainText(): void
    {
        $item = $this->renderItem(['translated' => ['name' => 'Test Product', 'description' => '<p>Soft&nbsp;cotton</p><p>Machine<br/>washable</p>']]);

        static::assertSame(['Soft cotton Machine washable'], $item['g:description']);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function emptyDescriptionProvider(): iterable
    {
        yield 'no description' => [null];
        yield 'markup without text' => ['<p>&nbsp;</p>'];
    }

    #[DataProvider('emptyDescriptionProvider')]
    public function testEmptyDescriptionFallsBackToTheTitle(?string $description): void
    {
        $item = $this->renderItem(['translated' => ['name' => 'Test Product', 'description' => $description]]);

        static::assertSame(['Test Product'], $item['g:description']);
    }

    #[DataProvider('escapeStrategyProvider')]
    public function testHostileProductValuesRenderWellFormedXmlUnchanged(string|false $strategy): void
    {
        $hostile = 'Tom & Jerry <"Bold"> ]]> \'x\'';
        $item = $this->renderItem(
            [
                'translated' => ['name' => $hostile, 'description' => null],
                'manufacturer' => ['translated' => ['name' => $hostile]],
                'manufacturerNumber' => $hostile,
                'parentId' => 'PARENT-1',
                'options' => [$this->option('group-color', $hostile), $this->option('group-fit', $hostile, $hostile)],
            ],
            ['color' => ['group-color'], 'custom_variants' => ['group-fit']],
            true,
            $strategy,
        );

        foreach (['g:title', 'g:brand', 'g:mpn', 'g:color'] as $field) {
            static::assertSame([$hostile], $item[$field], $field);
        }
        static::assertSame([$hostile.'='.$hostile], $item['additional_variant_attribute']);
    }

    public function testMissingIdentifiersAreDeclaredInsteadOfUsingTheShopNameAsBrand(): void
    {
        $item = $this->renderItem(['manufacturer' => null, 'ean' => 'not-a-gtin', 'manufacturerNumber' => null]);

        static::assertArrayNotHasKey('g:brand', $item);
        static::assertArrayNotHasKey('g:gtin', $item);
        static::assertSame(['no'], $item['g:identifier_exists']);
    }

    public function testAdditionalImagesSkipTheCoverAndVideos(): void
    {
        $item = $this->renderItem(['media' => [
            ['id' => 'cover', 'media' => ['url' => 'https://shop.test/media/p1.jpg']],
            ['id' => 'side', 'media' => ['url' => 'https://shop.test/media/side.png', 'mediaType' => ['name' => 'IMAGE']]],
            ['id' => 'clip', 'media' => ['url' => 'https://shop.test/media/clip.mp4', 'mediaType' => ['name' => 'VIDEO']]],
        ]]);

        static::assertSame(['https://shop.test/media/side.png'], $item['additional_image_link']);
    }

    public function testVariantIsGroupedByItsParentAndCarriesNormalizedVariantAttributes(): void
    {
        $item = $this->renderItem(
            [
                'parentId' => 'PARENT-1',
                'options' => [
                    $this->option('group-color', 'Blue'),
                    $this->option('group-gender', ' Male '),
                    $this->option('group-age', 'Adult'),
                    $this->option('group-condition', 'Used'),
                    $this->option('group-fit', 'Relaxed', 'Fit'),
                ],
            ],
            [
                'color' => ['group-color'],
                'gender' => ['group-gender'],
                'age_group' => ['group-age'],
                'condition' => ['group-condition'],
                'custom_variants' => ['group-fit'],
            ],
            true
        );

        static::assertSame(['SW-1'], $item['g:id']);
        static::assertSame(['PARENT-1'], $item['g:item_group_id']);
        static::assertSame(['Blue'], $item['g:color']);
        static::assertSame(['male'], $item['g:gender']);
        static::assertSame(['adult'], $item['g:age_group']);
        static::assertSame(['used'], $item['g:condition']);
        static::assertSame(['Fit=Relaxed'], $item['additional_variant_attribute']);
    }

    public function testMappedValuesOutsideMetaEnumerationsAreLeftOut(): void
    {
        $item = $this->renderItem(
            ['options' => [
                $this->option('group-gender', 'Herren'),
                $this->option('group-condition', 'Neu'),
            ]],
            ['gender' => ['group-gender'], 'condition' => ['group-condition']]
        );

        static::assertArrayNotHasKey('g:gender', $item);
        static::assertArrayNotHasKey('g:condition', $item);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function conditionSpellingProvider(): iterable
    {
        yield 'Meta enumeration value' => ['used_like_new', 'used_like_new'];
        yield 'words separated by spaces' => ['Used like new', 'used_like_new'];
        yield 'words separated by a spaced hyphen' => ['Used - Good', 'used_good'];
        yield 'mixed separators' => ['open-box_new', 'open_box_new'];
        yield 'upper case abbreviation' => [' CPO ', 'cpo'];
    }

    #[DataProvider('conditionSpellingProvider')]
    public function testConditionSpellingsOfAMetaValueAreNormalized(string $optionName, string $expected): void
    {
        $item = $this->renderItem(
            ['options' => [$this->option('group-condition', $optionName)]],
            ['condition' => ['group-condition']]
        );

        static::assertSame([$expected], $item['g:condition']);
    }

    public function testVariantsOfOneParentKeepTheirOwnIds(): void
    {
        $ids = [];
        foreach (['SW-1.1', 'SW-1.2'] as $productNumber) {
            $item = $this->renderItem(['id' => $productNumber, 'productNumber' => $productNumber, 'parentId' => 'PARENT-1'], [], true);
            static::assertSame(['PARENT-1'], $item['g:item_group_id']);
            $ids[] = $item['g:id'][0];
        }

        static::assertSame(['SW-1.1', 'SW-1.2'], $ids);
    }

    /**
     * @param array<string, mixed>        $productOverrides
     * @param array<string, list<string>> $variantMapping
     *
     * @return array<string, list<string>>
     */
    private function renderItem(array $productOverrides = [], array $variantMapping = [], bool $includeVariants = false, string|false $escapeStrategy = 'html'): array
    {
        $dom = $this->loadXml(
            '<rss xmlns:g="'.self::GOOGLE_NAMESPACE.'"><channel>'
            .$this->renderBody($productOverrides, $variantMapping, $includeVariants, $escapeStrategy)
            .'</channel></rss>'
        );

        $item = $dom->getElementsByTagName('item')->item(0);
        static::assertNotNull($item, 'The template rendered no item.');

        $fields = [];
        foreach ($item->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }

            $name = self::GOOGLE_NAMESPACE === $child->namespaceURI ? 'g:'.$child->localName : $child->nodeName;
            $value = 'additional_variant_attribute' === $name
                ? $child->getElementsByTagName('label')->item(0)?->textContent.'='.$child->getElementsByTagName('value')->item(0)?->textContent
                : $child->textContent;
            $fields[$name][] = $value;
        }

        return $fields;
    }

    /**
     * @param array<string, mixed>        $productOverrides
     * @param array<string, list<string>> $variantMapping
     */
    private function renderBody(array $productOverrides = [], array $variantMapping = [], bool $includeVariants = false, string|false $escapeStrategy = 'html'): string
    {
        $twig = new Environment(new ArrayLoader(['body' => $this->readTemplate('body.xml.twig')]), ['autoescape' => $escapeStrategy]);
        $twig->addFilter(new TwigFilter(
            'preg_replace',
            static fn (string $subject, string $pattern, string $replacement): string => (string) preg_replace($pattern, $replacement, $subject)
        ));
        $twig->addFunction(new TwigFunction(
            'entitySeoUrl',
            static fn (string $entityName, string $primaryKey): string => 'https://shop.test/detail/'.$primaryKey
        ));
        $twig->addFunction(new TwigFunction('agentic_product_measurements', static fn (mixed $product): array => [
            'weight' => ['value' => '1.5', 'unit' => 'kg', 'display' => '1.5 kg'],
        ]));

        return $twig->render('body', [
            'productExport' => ['includeVariants' => $includeVariants],
            'provider' => [
                'referringSalesChannel' => 'sc-123',
                'variantMapping' => $variantMapping,
            ],
            'product' => array_replace([
                'id' => 'PROD-1',
                'productNumber' => 'SW-1',
                'parentId' => null,
                'childCount' => 0,
                'name' => 'Test Product',
                'translated' => ['name' => 'Test Product', 'description' => 'A product'],
                'available' => true,
                'manufacturer' => ['translated' => ['name' => 'Acme Brand']],
                'ean' => '4006381333931',
                'calculatedPrice' => ['unitPrice' => 9.99],
                'calculatedPrices' => ['count' => 0],
                'coverId' => 'cover',
                'cover' => ['media' => ['url' => 'https://shop.test/media/p1.jpg']],
            ], $productOverrides),
            'context' => [
                'currency' => ['isoCode' => 'EUR', 'itemRounding' => ['decimals' => 2]],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function option(string $groupId, string $name, ?string $groupName = null): array
    {
        return [
            'groupId' => $groupId,
            'translated' => ['name' => $name],
            'group' => ['translated' => ['name' => $groupName ?? $groupId]],
        ];
    }

    private function loadXml(string $xml): \DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $loaded = $dom->loadXML($xml);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        static::assertTrue($loaded && [] === $errors, "Rendered feed is not well-formed XML.\nXML:\n{$xml}\nErrors: ".var_export($errors, true));

        return $dom;
    }

    private function readTemplate(string $name): string
    {
        return $this->readTemplateModule(self::TEMPLATE_DIR.'/'.$name.'.js');
    }
}
