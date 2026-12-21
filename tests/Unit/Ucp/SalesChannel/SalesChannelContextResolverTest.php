<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\Currency\CurrencyCollection;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\Currency\SalesChannel\AbstractCurrencyRoute;
use Shopware\Core\System\Currency\SalesChannel\CurrencyRouteResponse;
use Shopware\Core\System\Language\LanguageCollection;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\Language\SalesChannel\AbstractLanguageRoute;
use Shopware\Core\System\Language\SalesChannel\LanguageRouteResponse;
use Shopware\Core\System\Locale\LocaleEntity;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\ContextTokenResponse;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Swag\AgenticCommerce\Ucp\SalesChannel\LocalePreference;
use Swag\AgenticCommerce\Ucp\SalesChannel\LocaleSelection;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelContextResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelLocaleSelector;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * @internal
 */
#[CoversClass(SalesChannelContextResolver::class)]
#[CoversClass(LocaleSelection::class)]
final class SalesChannelContextResolverTest extends TestCase
{
    private const SALES_CHANNEL = 'sales-channel-id';
    private const TOKEN = 'cart-token';
    private const ENGLISH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1';
    private const GERMAN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa2';
    private const EURO = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb1';
    private const DOLLAR = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb2';

    /** @var array<string, mixed> what core stored for the token */
    private array $payload = [];

    /** @var list<SalesChannelContextServiceParameters> */
    private array $builds = [];

    /** @var list<array<string, mixed>> */
    private array $switches = [];

    private SalesChannelContextResolver $resolver;

    protected function setUp(): void
    {
        $persister = $this->createMock(SalesChannelContextPersister::class);
        $persister->method('load')->willReturnCallback(fn (): array => $this->payload);

        $contextService = $this->createMock(SalesChannelContextServiceInterface::class);
        $contextService->method('get')->willReturnCallback(function (SalesChannelContextServiceParameters $parameters): SalesChannelContext {
            $this->builds[] = $parameters;
            $salesChannel = new SalesChannelEntity();
            $salesChannel->setId(self::SALES_CHANNEL);
            $salesChannel->setLanguageId(self::ENGLISH);

            $context = $this->createMock(SalesChannelContext::class);
            $context->method('getSalesChannel')->willReturn($salesChannel);
            $context->method('getLanguageId')->willReturn($parameters->getLanguageId() ?? self::ENGLISH);
            // As in core: a currency stored for the token wins over the parameter.
            $context->method('getCurrencyId')->willReturn($this->payload['currencyId'] ?? $parameters->getCurrencyId() ?? self::EURO);

            return $context;
        });

        $switchRoute = $this->createMock(AbstractContextSwitchRoute::class);
        $switchRoute->method('switchContext')->willReturnCallback(function (RequestDataBag $data): ContextTokenResponse {
            /** @var array<string, mixed> $parameters */
            $parameters = $data->all();
            $this->switches[] = $parameters;
            $this->payload = [...$this->payload, ...$parameters];

            return new ContextTokenResponse(self::TOKEN);
        });

        $this->resolver = new SalesChannelContextResolver(
            new RequestSalesChannelResolver(new SalesChannelDomainResolver($this->domainRepository()), new RequestStack()),
            $contextService,
            $persister,
            new SalesChannelLocaleSelector($this->languageRoute(), $this->currencyRoute()),
            $switchRoute,
        );
    }

    public function testWithoutAHintTheMatchedDomainSelectsLanguageAndCurrency(): void
    {
        $context = $this->resolver->resolve(self::TOKEN, $this->request());

        static::assertSame(self::ENGLISH, $context->getLanguageId());
        static::assertCount(1, $this->builds);
        static::assertSame(self::EURO, $this->builds[0]->getCurrencyId());
        static::assertSame([], $this->switches);
    }

    public function testTheUcpContextIsStoredForTheTokenSoTheCartKeepsIt(): void
    {
        $context = $this->resolver->resolve(self::TOKEN, $this->request(), new LocalePreference('de-DE', 'USD'));

        static::assertSame([['languageId' => self::GERMAN, 'currencyId' => self::DOLLAR]], $this->switches);
        static::assertSame(self::GERMAN, $context->getLanguageId());
        static::assertSame(self::DOLLAR, $context->getCurrencyId());

        $later = $this->resolver->resolve(self::TOKEN, $this->request());

        static::assertSame(self::GERMAN, $later->getLanguageId());
        static::assertSame(self::DOLLAR, $later->getCurrencyId());
        static::assertCount(1, $this->switches);
    }

    public function testAUcpContextAlreadyStoredForTheTokenIsNotStoredAgain(): void
    {
        $this->payload = ['languageId' => self::GERMAN, 'currencyId' => self::DOLLAR];

        $context = $this->resolver->resolve(self::TOKEN, $this->request(), new LocalePreference('de-DE', 'USD'));

        static::assertSame(self::GERMAN, $context->getLanguageId());
        static::assertSame([], $this->switches);
        static::assertCount(1, $this->builds);
    }

    public function testATransientContextTakesTheUcpContextWithoutStoringIt(): void
    {
        $context = $this->resolver->resolveTransient(self::TOKEN, $this->request(), new LocalePreference('de', 'usd'));

        static::assertSame(self::GERMAN, $context->getLanguageId());
        static::assertSame(self::DOLLAR, $context->getCurrencyId());
        static::assertSame([], $this->switches);
    }

    public function testAHeaderSelectsTheLanguageWithoutStoringIt(): void
    {
        $context = $this->resolver->resolve(self::TOKEN, $this->request(['Accept-Language' => 'de-DE']));

        static::assertSame(self::GERMAN, $context->getLanguageId());
        static::assertSame([], $this->switches);
    }

    public function testALanguageAnEarlierUcpContextStoredWinsOverTheHeader(): void
    {
        $this->payload = ['languageId' => self::GERMAN];

        $context = $this->resolver->resolve(self::TOKEN, $this->request(['Accept-Language' => 'en-GB']));

        static::assertSame(self::GERMAN, $context->getLanguageId());
        static::assertCount(1, $this->builds);
    }

    public function testAHintTheChannelDoesNotOfferKeepsTheMatchedDomain(): void
    {
        $context = $this->resolver->resolve(self::TOKEN, $this->request(), new LocalePreference('fr-FR', 'JPY'));

        static::assertSame(self::ENGLISH, $context->getLanguageId());
        static::assertSame(self::EURO, $context->getCurrencyId());
        static::assertSame([], $this->switches);
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(array $headers = []): RequestContext
    {
        return new RequestContext(
            Transport::Rest,
            new HttpRequest('POST', 'https://shop.example/ucp/v1/carts', $headers),
            RuntimeConfig::builder('https://shop.example')->build(),
            'request-id',
        );
    }

    /**
     * @return EntityRepository<SalesChannelDomainCollection>&MockObject
     */
    private function domainRepository(): EntityRepository
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setId('domain-id');
        $domain->setSalesChannelId(self::SALES_CHANNEL);
        $domain->setUrl('https://shop.example');
        $domain->setLanguageId(self::ENGLISH);
        $domain->setCurrencyId(self::EURO);

        /** @var EntityRepository<SalesChannelDomainCollection>&MockObject $repository */
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
            'sales_channel_domain',
            1,
            new SalesChannelDomainCollection([$domain]),
            null,
            $criteria,
            $context,
        ));

        return $repository;
    }

    private function languageRoute(): AbstractLanguageRoute
    {
        $languages = new LanguageCollection();
        foreach ([self::ENGLISH => 'en-GB', self::GERMAN => 'de-DE'] as $id => $code) {
            $locale = new LocaleEntity();
            $locale->setId('locale-'.$id);
            $locale->setCode($code);
            $language = new LanguageEntity();
            $language->setId($id);
            $language->setTranslationCode($locale);
            $languages->add($language);
        }

        $route = $this->createMock(AbstractLanguageRoute::class);
        $route->method('load')->willReturn(new LanguageRouteResponse(new EntitySearchResult('language', 2, $languages, null, new Criteria(), Context::createDefaultContext())));

        return $route;
    }

    private function currencyRoute(): AbstractCurrencyRoute
    {
        $currencies = new CurrencyCollection();
        foreach ([self::EURO => 'EUR', self::DOLLAR => 'USD'] as $id => $isoCode) {
            $currency = new CurrencyEntity();
            $currency->setId($id);
            $currency->setIsoCode($isoCode);
            $currencies->add($currency);
        }

        $route = $this->createMock(AbstractCurrencyRoute::class);
        $route->method('load')->willReturn(new CurrencyRouteResponse($currencies));

        return $route;
    }
}
