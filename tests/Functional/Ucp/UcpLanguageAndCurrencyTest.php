<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Functional\Ucp;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The buyer's `context.language` and `context.currency` select a language and a currency of the
 * sales channel, and so does `Accept-Language` over REST.
 *
 * @internal
 */
final class UcpLanguageAndCurrencyTest extends TestCase
{
    use UcpFlowTestBehaviour;

    private string $productId;

    protected function setUp(): void
    {
        $this->configureUcpRuntime();
        $this->productId = $this->seedStorefrontProduct('Kernel Test Album');

        $context = Context::createDefaultContext();
        $container = static::getContainer();
        $container->get('product.repository')->update([[
            'id' => $this->productId,
            'translations' => ['de-DE' => ['name' => 'Kernel Testalbum']],
        ]], $context);
        $this->assignToTheSalesChannel('languages', $this->languageIdOf('de-DE'));
        $this->assignToTheSalesChannel('currencies', $this->currencyIdOf('USD'));
    }

    public function testTheUcpContextSelectsTheLanguageAndCurrencyOfAProduct(): void
    {
        $product = $this->ucpRequest('POST', '/ucp/v1/catalog/product', [
            'id' => $this->productId,
            'context' => ['language' => 'de-DE', 'currency' => 'USD'],
        ]);

        static::assertSame(Response::HTTP_OK, $product->getStatusCode(), (string) $product->getContent());
        static::assertSame('Kernel Testalbum', $this->decode($product)['product']['title'] ?? null);
        static::assertStringContainsString('"currency":"USD"', (string) $product->getContent());
        static::assertStringNotContainsString('"currency":"EUR"', (string) $product->getContent());
    }

    public function testAcceptLanguageSelectsTheLanguageOverRest(): void
    {
        $lookup = $this->ucpRequest('POST', '/ucp/v1/catalog/lookup', ['ids' => [$this->productId]], ['HTTP_ACCEPT_LANGUAGE' => 'de-CH, en;q=0.5']);

        static::assertSame(Response::HTTP_OK, $lookup->getStatusCode(), (string) $lookup->getContent());
        static::assertSame('Kernel Testalbum', $this->decode($lookup)['products'][0]['title'] ?? null);
    }

    public function testTheUcpContextLanguageWinsOverAcceptLanguage(): void
    {
        $lookup = $this->ucpRequest('POST', '/ucp/v1/catalog/lookup', [
            'ids' => [$this->productId],
            'context' => ['language' => 'en-GB'],
        ], ['HTTP_ACCEPT_LANGUAGE' => 'de-DE']);

        static::assertSame(Response::HTTP_OK, $lookup->getStatusCode(), (string) $lookup->getContent());
        static::assertSame('Kernel Test Album', $this->decode($lookup)['products'][0]['title'] ?? null);
    }

    public function testACartKeepsTheCurrencyItsContextSelected(): void
    {
        $create = $this->ucpRequest('POST', '/ucp/v1/carts', [
            'line_items' => [['item' => ['id' => $this->productId], 'quantity' => 1]],
            'context' => ['currency' => 'USD'],
        ]);
        static::assertSame(Response::HTTP_CREATED, $create->getStatusCode(), (string) $create->getContent());
        $cart = $this->decode($create);
        static::assertSame('USD', $cart['currency'] ?? null);

        $get = $this->ucpRequest('GET', '/ucp/v1/carts/'.$cart['id']);

        static::assertSame(Response::HTTP_OK, $get->getStatusCode(), (string) $get->getContent());
        static::assertSame('USD', $this->decode($get)['currency'] ?? null);
    }

    public function testACurrencyTheSalesChannelDoesNotOfferIsIgnored(): void
    {
        $create = $this->ucpRequest('POST', '/ucp/v1/carts', [
            'line_items' => [['item' => ['id' => $this->productId], 'quantity' => 1]],
            'context' => ['currency' => 'JPY'],
        ]);

        static::assertSame(Response::HTTP_CREATED, $create->getStatusCode(), (string) $create->getContent());
        static::assertSame('EUR', $this->decode($create)['currency'] ?? null);
    }

    /**
     * Some lines' test databases assign it already, and assigning it twice fails.
     */
    private function assignToTheSalesChannel(string $association, string $id): void
    {
        $repository = static::getContainer()->get('sales_channel.repository');
        $criteria = (new Criteria([$this->ucpSalesChannelId]))->addAssociation($association);
        $assigned = $repository->search($criteria, Context::createDefaultContext())->first()?->get($association);
        static::assertInstanceOf(EntityCollection::class, $assigned);
        if (!$assigned->has($id)) {
            $repository->update([['id' => $this->ucpSalesChannelId, $association => [['id' => $id]]]], Context::createDefaultContext());
        }
    }

    private function languageIdOf(string $localeCode): string
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('locale.code', $localeCode));
        $languageId = static::getContainer()->get('language.repository')->searchIds($criteria, Context::createDefaultContext())->firstId();
        static::assertIsString($languageId, \sprintf('Expected a language with the locale %s in the test database.', $localeCode));

        return $languageId;
    }

    private function currencyIdOf(string $isoCode): string
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('isoCode', $isoCode));
        $currencyId = static::getContainer()->get('currency.repository')->searchIds($criteria, Context::createDefaultContext())->firstId();
        static::assertIsString($currencyId, \sprintf('Expected the currency %s in the test database.', $isoCode));

        return $currencyId;
    }
}
