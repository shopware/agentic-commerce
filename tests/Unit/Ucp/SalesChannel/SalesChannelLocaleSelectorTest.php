<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\Currency\CurrencyCollection;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\Currency\SalesChannel\AbstractCurrencyRoute;
use Shopware\Core\System\Currency\SalesChannel\CurrencyRouteResponse;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\Language\SalesChannel\AbstractLanguageRoute;
use Shopware\Core\System\Language\SalesChannel\LanguageRouteResponse;
use Shopware\Core\System\Locale\LocaleEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Swag\AgenticCommerce\Ucp\SalesChannel\LocalePreference;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelLocaleSelector;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * @internal
 */
#[CoversClass(SalesChannelLocaleSelector::class)]
#[CoversClass(LocalePreference::class)]
final class SalesChannelLocaleSelectorTest extends TestCase
{
    private const ENGLISH_GB = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1';
    private const ENGLISH_US = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2';
    private const GERMAN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa3';
    private const NOT_ASSIGNED = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa4';
    private const EURO = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb1';
    private const DOLLAR = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb2';

    /** @var array<string, string> locale code by language id, what the channel offers */
    private array $languages = [self::ENGLISH_GB => 'en-GB', self::ENGLISH_US => 'en-US', self::GERMAN => 'de-DE'];

    /** @var array<string, string> */
    private array $currencies = [self::EURO => 'EUR', self::DOLLAR => 'USD'];

    private string $languageInUse = self::GERMAN;

    private string $channelDefaultLanguage = self::ENGLISH_GB;

    private SalesChannelLocaleSelector $selector;

    protected function setUp(): void
    {
        $languageRoute = $this->createMock(AbstractLanguageRoute::class);
        $languageRoute->method('load')->willReturnCallback(function (): LanguageRouteResponse {
            $languages = new LanguageCollection();
            foreach ($this->languages as $id => $code) {
                $locale = new LocaleEntity();
                $locale->setId('locale-'.$id);
                $locale->setCode($code);
                $language = new LanguageEntity();
                $language->setId($id);
                $language->setTranslationCode($locale);
                $languages->add($language);
            }

            return new LanguageRouteResponse(new EntitySearchResult('language', $languages->count(), $languages, null, new Criteria(), Context::createDefaultContext()));
        });

        $currencyRoute = $this->createMock(AbstractCurrencyRoute::class);
        $currencyRoute->method('load')->willReturnCallback(function (): CurrencyRouteResponse {
            $currencies = new CurrencyCollection();
            foreach ($this->currencies as $id => $isoCode) {
                $currency = new CurrencyEntity();
                $currency->setId($id);
                $currency->setIsoCode($isoCode);
                $currencies->add($currency);
            }

            return new CurrencyRouteResponse($currencies);
        });

        $this->selector = new SalesChannelLocaleSelector($languageRoute, $currencyRoute);
    }

    public function testALanguageTagSelectsTheLanguageWithThatLocaleAndAnIsoCodeTheCurrency(): void
    {
        $selection = $this->selector->requested(new LocalePreference('en-us', 'usd'), $this->context());

        static::assertSame(self::ENGLISH_US, $selection->languageId);
        static::assertSame(self::DOLLAR, $selection->currencyId);
    }

    public function testATagWithoutAnExactMatchSelectsALanguageOfTheSamePrimarySubtagPreferringTheChannelDefault(): void
    {
        $selection = $this->selector->requested(new LocalePreference('en'), $this->context());

        static::assertSame(self::ENGLISH_GB, $selection->languageId);
    }

    public function testTheLanguageInUseWinsAmongLanguagesOfTheSamePrimarySubtag(): void
    {
        $this->languageInUse = self::ENGLISH_US;

        $selection = $this->selector->requested(new LocalePreference('en-AU'), $this->context());

        static::assertSame(self::ENGLISH_US, $selection->languageId);
    }

    public function testALanguageOrCurrencyTheChannelDoesNotOfferSelectsNothing(): void
    {
        $selection = $this->selector->requested(new LocalePreference('fr-FR', 'JPY'), $this->context());

        static::assertTrue($selection->isEmpty());
    }

    public function testTheUcpContextOfACheckoutIsReadFromItsWireObject(): void
    {
        $selection = $this->selector->requested(LocalePreference::fromCheckoutContext(['language' => 'de', 'currency' => 'EUR', 'address_country' => 'DE']), $this->context());

        static::assertSame(self::GERMAN, $selection->languageId);
        static::assertSame(self::EURO, $selection->currencyId);
    }

    public function testAcceptLanguageOverRestSelectsTheFirstOfferedLanguageByQuality(): void
    {
        $request = $this->request(Transport::Rest, 'https://shop.example/ucp/v1/catalog/search', ['Accept-Language' => 'fr-FR;q=0.9, en-US;q=0.5, de-DE;q=0.7']);

        $selection = $this->selector->fromHeaders($request, $this->context());

        static::assertSame(self::GERMAN, $selection->languageId);
        static::assertNull($selection->currencyId);
    }

    public function testAcceptLanguageIsNotReadOverMcp(): void
    {
        $request = $this->request(Transport::Mcp, 'https://shop.example/store-api/_mcp', ['Accept-Language' => 'en-US']);

        static::assertTrue($this->selector->fromHeaders($request, $this->context())->isEmpty());
    }

    public function testTheStoreApiHeadersSelectAnOfferedLanguageAndCurrencyOnStoreApiMcp(): void
    {
        $request = $this->request(Transport::Mcp, 'https://shop.example/store-api/_mcp?toolsets=ucp', [
            'sw-language-id' => strtoupper(self::ENGLISH_US),
            'sw-currency-id' => self::DOLLAR,
        ]);

        $selection = $this->selector->fromHeaders($request, $this->context());

        static::assertSame(self::ENGLISH_US, $selection->languageId);
        static::assertSame(self::DOLLAR, $selection->currencyId);
    }

    public function testAStoreApiHeaderNamingALanguageTheChannelDoesNotOfferSelectsNothing(): void
    {
        $request = $this->request(Transport::Mcp, 'https://shop.example/store-api/_mcp', ['sw-language-id' => self::NOT_ASSIGNED]);

        static::assertTrue($this->selector->fromHeaders($request, $this->context())->isEmpty());
    }

    public function testTheStoreApiHeadersAreNotReadBehindTheUcpMcpProxy(): void
    {
        $request = $this->request(Transport::Mcp, 'https://shop.example/ucp/mcp', ['sw-currency-id' => self::DOLLAR]);

        static::assertTrue($this->selector->fromHeaders($request, $this->context())->isEmpty());
    }

    private function context(): SalesChannelContext
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('sales-channel-id');
        $salesChannel->setLanguageId($this->channelDefaultLanguage);

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getLanguageId')->willReturn($this->languageInUse);
        $context->method('getSalesChannel')->willReturn($salesChannel);

        return $context;
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(Transport $transport, string $uri, array $headers): RequestContext
    {
        return new RequestContext($transport, new HttpRequest('POST', $uri, $headers), RuntimeConfig::builder('https://shop.example')->build(), 'request-id');
    }
}
