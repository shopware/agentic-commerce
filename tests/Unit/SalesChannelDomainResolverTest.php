<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolverCacheInvalidator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * @internal
 */
#[CoversClass(SalesChannelDomainResolver::class)]
#[CoversClass(SalesChannelDomainResolverCacheInvalidator::class)]
final class SalesChannelDomainResolverTest extends TestCase
{
    public function testItNarrowsDomainQueryByHostWithoutArbitraryLimit(): void
    {
        $repository = $this->domainRepository([$this->domain('domain-a', 'sales-channel-a', 'https://shop.example')], assertCriteria: static function (Criteria $criteria): void {
            static::assertNull($criteria->getLimit());
            static::assertCount(1, $criteria->getFilters());

            $filter = $criteria->getFilters()[0];
            static::assertInstanceOf(MultiFilter::class, $filter);
            static::assertSame(MultiFilter::CONNECTION_OR, $filter->getOperator());

            $containsFilters = $filter->getQueries();
            static::assertNotEmpty($containsFilters);

            $containsFilterValues = [];
            foreach ($containsFilters as $containsFilter) {
                static::assertInstanceOf(ContainsFilter::class, $containsFilter);
                $containsFilterValues[] = (string) $containsFilter->getValue();
            }

            static::assertContains('://shop.example', $containsFilterValues);
        });

        $resolver = new SalesChannelDomainResolver($repository);

        static::assertSame('sales-channel-a', $resolver->resolveByAbsoluteUri('https://shop.example/ucp/profile')?->salesChannelId);
    }

    public function testItResolvesDirectDomainHitBeforePrefixMatch(): void
    {
        $resolver = new SalesChannelDomainResolver($this->domainRepository([
            $this->domain('domain-root', 'sales-channel-root', 'https://shop.example'),
            $this->domain('domain-shop', 'sales-channel-shop', 'https://shop.example/shop'),
        ]));

        $resolution = $resolver->resolveByAbsoluteUri('https://shop.example/shop');

        static::assertNotNull($resolution);
        static::assertSame('sales-channel-shop', $resolution->salesChannelId);
        static::assertSame('domain-shop', $resolution->domainId);
        static::assertSame('https://shop.example/shop', $resolution->baseUrl);
    }

    public function testItUsesLongestMatchingDomainUrlPrefix(): void
    {
        $resolver = new SalesChannelDomainResolver($this->domainRepository([
            $this->domain('domain-root', 'sales-channel-root', 'https://shop.example'),
            $this->domain('domain-shop', 'sales-channel-shop', 'https://shop.example/shop'),
            $this->domain('domain-shop-de', 'sales-channel-shop-de', 'https://shop.example/shop/de'),
        ]));

        $resolution = $resolver->resolveByAbsoluteUri('https://shop.example/shop/de/cart');

        static::assertNotNull($resolution);
        static::assertSame('sales-channel-shop-de', $resolution->salesChannelId);
        static::assertSame('domain-shop-de', $resolution->domainId);
    }

    public function testItDoesNotMatchPartialPathSegments(): void
    {
        $resolver = new SalesChannelDomainResolver($this->domainRepository([
            $this->domain('domain-shop', 'sales-channel-shop', 'https://shop.example/shop'),
        ]));

        static::assertNull($resolver->resolveByAbsoluteUri('https://shop.example/shopping/cart'));
        $resolution = $resolver->resolveByAbsoluteUri('https://shop.example/shop/cart');

        static::assertNotNull($resolution);
        static::assertSame('sales-channel-shop', $resolution->salesChannelId);
    }

    public function testItRequiresSchemeAndPortToMatchAbsoluteUris(): void
    {
        $resolver = new SalesChannelDomainResolver($this->domainRepository([
            $this->domain('domain-http', 'sales-channel-http', 'http://shop.example'),
            $this->domain('domain-https-port', 'sales-channel-https-port', 'https://shop.example:8443'),
        ]));

        static::assertNull($resolver->resolveByAbsoluteUri('https://shop.example/cart'));
        static::assertNull($resolver->resolveByAbsoluteUri('https://shop.example:9443/cart'));
        $resolution = $resolver->resolveByAbsoluteUri('https://shop.example:8443/cart');

        static::assertNotNull($resolution);
        static::assertSame('sales-channel-https-port', $resolution->salesChannelId);
    }

    public function testItResolvesSameHostVirtualPathsToDifferentDomains(): void
    {
        $resolver = new SalesChannelDomainResolver($this->domainRepository([
            $this->domain('domain-de', 'sales-channel-de', 'https://shop.example/de'),
            $this->domain('domain-en', 'sales-channel-en', 'https://shop.example/en'),
        ]));

        $germanResolution = $resolver->resolveByAbsoluteUri('https://shop.example/de/products');
        $englishResolution = $resolver->resolveByAbsoluteUri('https://shop.example/en/products');

        static::assertNotNull($germanResolution);
        static::assertNotNull($englishResolution);
        static::assertSame('sales-channel-de', $germanResolution->salesChannelId);
        static::assertSame('sales-channel-en', $englishResolution->salesChannelId);
    }

    public function testItResolvesATransformedRequestByTheUriBeforeCoreStrippedThePathPrefix(): void
    {
        $resolver = new SalesChannelDomainResolver($this->domainRepository([
            $this->domain('domain-root', 'sales-channel-root', 'https://shop.example'),
            $this->domain('domain-de', 'sales-channel-de', 'https://shop.example/de'),
        ]));
        $transformedRequest = Request::create('https://shop.example/.well-known/ucp');
        $transformedRequest->attributes->set(RequestTransformer::ORIGINAL_REQUEST_URI, '/de/.well-known/ucp');

        static::assertSame('https://shop.example/de/.well-known/ucp', SalesChannelDomainResolver::absoluteRequestUri($transformedRequest));
        static::assertSame('sales-channel-de', $resolver->resolveByRequest($transformedRequest)?->salesChannelId);
    }

    public function testItResolvesAnUntransformedRequestByItsOwnUri(): void
    {
        $resolver = new SalesChannelDomainResolver($this->domainRepository([
            $this->domain('domain-root', 'sales-channel-root', 'https://shop.example'),
            $this->domain('domain-de', 'sales-channel-de', 'https://shop.example/de'),
        ]));

        static::assertSame('sales-channel-de', $resolver->resolveByRequest(Request::create('https://shop.example/de/products'))?->salesChannelId);
    }

    public function testItMatchesPunycodeRequestHostAgainstUnicodeDomain(): void
    {
        $resolver = new SalesChannelDomainResolver($this->domainRepository([
            $this->domain('domain-unicode', 'sales-channel-unicode', 'http://würmer.test'),
        ]));

        $resolution = $resolver->resolveByAbsoluteUri('http://xn--wrmer-kva.test/ucp/profile');

        static::assertNotNull($resolution);
        static::assertSame('sales-channel-unicode', $resolution->salesChannelId);
        static::assertSame('domain-unicode', $resolution->domainId);
    }

    public function testItUsesInjectedCacheForRepeatedLookups(): void
    {
        /** @var EntityRepository<SalesChannelDomainCollection>&MockObject $repository */
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(static::once())
            ->method('search')
            ->willReturnCallback(fn (Criteria $criteria, Context $context): EntitySearchResult => $this->searchResult(
                [$this->domain('domain-a', 'sales-channel-a', 'https://shop.example')],
                $criteria,
                $context,
            ));

        $cachedValue = null;
        $cache = $this->createMock(TagAwareCacheInterface::class);
        $cache->expects(static::exactly(2))
            ->method('get')
            ->willReturnCallback(function (string $key, callable $callback) use (&$cachedValue): array {
                if (null !== $cachedValue) {
                    return $cachedValue;
                }

                $item = $this->createMock(ItemInterface::class);
                $item->expects(static::once())
                    ->method('tag')
                    ->with(SalesChannelDomainResolver::CACHE_TAG)
                    ->willReturnSelf();

                $cachedValue = $callback($item);

                return $cachedValue;
            });

        $resolver = new SalesChannelDomainResolver($repository, $cache);

        $firstResolution = $resolver->resolveByAbsoluteUri('https://shop.example/one');
        $secondResolution = $resolver->resolveByAbsoluteUri('https://shop.example/two');

        static::assertNotNull($firstResolution);
        static::assertNotNull($secondResolution);
        static::assertSame('sales-channel-a', $firstResolution->salesChannelId);
        static::assertSame('sales-channel-a', $secondResolution->salesChannelId);
    }

    public function testWithoutAnythingToPreferItResolvesTheOldestDomainOfASalesChannel(): void
    {
        $resolver = new SalesChannelDomainResolver($this->domainRepository([
            $this->domain('domain-de', 'sales-channel-a', 'https://shop.example/de/'),
            $this->domain('domain-en', 'sales-channel-a', 'https://shop.example/en'),
        ], assertCriteria: static function (Criteria $criteria): void {
            static::assertEquals([new EqualsFilter('salesChannelId', 'sales-channel-a')], $criteria->getFilters());
            static::assertEquals([new FieldSorting('createdAt'), new FieldSorting('id')], $criteria->getSorting());
        }));

        $resolution = $resolver->resolveDomainOf('sales-channel-a');

        static::assertNotNull($resolution);
        static::assertSame('sales-channel-a', $resolution->salesChannelId);
        static::assertSame('domain-de', $resolution->domainId);
        static::assertSame('https://shop.example/de', $resolution->baseUrl);
        static::assertSame('language-domain-de', $resolution->languageId);
        static::assertSame('currency-domain-de', $resolution->currencyId);
    }

    public function testTheExternalStorefrontDomainComesBeforeTheOldest(): void
    {
        if (!property_exists(SalesChannelDomainEntity::class, 'isExternalStorefront')) {
            static::markTestSkipped('Shopware before 6.7.14 has no external storefront domain.');
        }
        $frontend = $this->domain('domain-frontend', 'sales-channel-headless', 'https://frontend.example');
        $frontend->assign(['isExternalStorefront' => true]);
        $resolver = new SalesChannelDomainResolver($this->domainRepository([
            $this->domain('domain-api', 'sales-channel-headless', 'https://api.example'),
            $frontend,
        ]));

        static::assertSame('https://frontend.example', $resolver->resolveDomainOf('sales-channel-headless')?->baseUrl);
    }

    public function testTheDomainInTheLanguageAndCurrencyAskedForComesBeforeTheOldest(): void
    {
        $resolver = new SalesChannelDomainResolver($this->domainRepository([
            $this->domain('domain-de', 'sales-channel-a', 'https://shop.example/de'),
            $this->domain('domain-en', 'sales-channel-a', 'https://shop.example/en'),
        ]));

        $resolution = $resolver->resolveDomainOf('sales-channel-a', 'language-domain-en', 'currency-domain-en');

        static::assertSame('domain-en', $resolution?->domainId);
    }

    public function testWithoutALanguageAskedForTheDomainInTheChannelDefaultsComesFirst(): void
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('sales-channel-a');
        $salesChannel->setLanguageId('language-domain-en');
        $salesChannel->setCurrencyId('currency-domain-en');
        $domains = [
            $this->domain('domain-de', 'sales-channel-a', 'https://shop.example/de'),
            $this->domain('domain-en', 'sales-channel-a', 'https://shop.example/en'),
        ];
        foreach ($domains as $domain) {
            $domain->setSalesChannel($salesChannel);
        }
        $resolver = new SalesChannelDomainResolver($this->domainRepository($domains));

        static::assertSame('domain-en', $resolver->resolveDomainOf('sales-channel-a')?->domainId);
    }

    public function testASalesChannelWithoutADomainHasNoDomainToResolve(): void
    {
        $resolver = new SalesChannelDomainResolver($this->domainRepository([]));

        static::assertNull($resolver->resolveDomainOf('sales-channel-headless'));
    }

    public function testWithoutAMatchingDomainItResolvesTheSalesChannelWhoseProfileDomainTheRequestIsOn(): void
    {
        $resolver = new SalesChannelDomainResolver(
            $this->domainRepository([]),
            configRepository: $this->profileDomains(['sales-channel-headless' => 'https://frontend.example']),
        );

        $resolution = $resolver->resolveByAbsoluteUri('https://frontend.example/.well-known/ucp/2026-04-08');

        static::assertNotNull($resolution);
        static::assertSame('sales-channel-headless', $resolution->salesChannelId);
        static::assertSame('https://frontend.example', $resolution->baseUrl);
        static::assertNull($resolution->domainId);
        static::assertNull($resolution->languageId);
        static::assertNull($resolution->currencyId);
    }

    public function testAProfileDomainIsMatchedLikeADomainOnSchemeHostCaseAndDefaultPort(): void
    {
        $resolver = new SalesChannelDomainResolver(
            $this->domainRepository([]),
            configRepository: $this->profileDomains(['sales-channel-headless' => 'https://Frontend.example/']),
        );

        static::assertSame('sales-channel-headless', $resolver->resolveByAbsoluteUri('https://frontend.EXAMPLE:443/.well-known/ucp')?->salesChannelId);
        static::assertNull($resolver->resolveByAbsoluteUri('http://frontend.example/.well-known/ucp'));
        static::assertNull($resolver->resolveByAbsoluteUri('https://frontend.example:8443/.well-known/ucp'));
        static::assertNull($resolver->resolveByAbsoluteUri('https://other.example/.well-known/ucp'));
    }

    public function testADomainOfASalesChannelWinsOverTheProfileDomainOfAnother(): void
    {
        $resolver = new SalesChannelDomainResolver(
            $this->domainRepository([$this->domain('domain-shop', 'sales-channel-shop', 'https://shop.example')]),
            configRepository: $this->profileDomains(['sales-channel-headless' => 'https://shop.example']),
        );

        static::assertSame('sales-channel-shop', $resolver->resolveByAbsoluteUri('https://shop.example/.well-known/ucp')?->salesChannelId);
    }

    public function testAProfileDomainTwoSalesChannelsConfigureResolvesToNeither(): void
    {
        $resolver = new SalesChannelDomainResolver(
            $this->domainRepository([]),
            configRepository: $this->profileDomains([
                'sales-channel-a' => 'https://frontend.example',
                'sales-channel-b' => 'https://FRONTEND.example/',
            ]),
        );

        static::assertNull($resolver->resolveByAbsoluteUri('https://frontend.example/.well-known/ucp'));
    }

    public function testTheLongestProfileDomainTheRequestIsOnWins(): void
    {
        $resolver = new SalesChannelDomainResolver(
            $this->domainRepository([]),
            configRepository: $this->profileDomains([
                'sales-channel-root' => 'https://frontend.example',
                'sales-channel-de' => 'https://frontend.example/de',
            ]),
        );

        static::assertSame('sales-channel-de', $resolver->resolveByAbsoluteUri('https://frontend.example/de/ucp/v1/catalog/search')?->salesChannelId);
        static::assertSame('sales-channel-root', $resolver->resolveByAbsoluteUri('https://frontend.example/.well-known/ucp')?->salesChannelId);
    }

    public function testTheProfileDomainsAreCachedUnderTheResolverTag(): void
    {
        $configRepository = $this->createMock(UcpConfigRepositoryInterface::class);
        $configRepository->expects(static::once())
            ->method('profileDomains')
            ->willReturn(['sales-channel-headless' => 'https://frontend.example']);

        $cached = [];
        $cache = $this->createMock(TagAwareCacheInterface::class);
        $cache->method('get')
            ->willReturnCallback(function (string $key, callable $callback) use (&$cached): array {
                if (!\array_key_exists($key, $cached)) {
                    $item = $this->createMock(ItemInterface::class);
                    $item->expects(static::once())->method('tag')->with(SalesChannelDomainResolver::CACHE_TAG)->willReturnSelf();
                    $cached[$key] = $callback($item);
                }

                return $cached[$key];
            });

        $resolver = new SalesChannelDomainResolver($this->domainRepository([]), $cache, $configRepository);

        static::assertSame('sales-channel-headless', $resolver->resolveByAbsoluteUri('https://frontend.example/.well-known/ucp')?->salesChannelId);
        static::assertSame('sales-channel-headless', $resolver->resolveByAbsoluteUri('https://frontend.example/ucp/v1')?->salesChannelId);
    }

    public function testCacheInvalidatorSubscribesToDomainWriteEvents(): void
    {
        $events = SalesChannelDomainResolverCacheInvalidator::getSubscribedEvents();

        static::assertSame('invalidate', $events['sales_channel_domain.written']);
        static::assertSame('invalidate', $events['sales_channel_domain.deleted']);
        static::assertSame('invalidate', $events['sales_channel.deleted']);
        static::assertSame('invalidate', $events['sales_channel.written']);
    }

    public function testCacheInvalidatorInvalidatesResolverTag(): void
    {
        $cache = $this->createMock(TagAwareCacheInterface::class);
        $cache->expects(static::once())
            ->method('invalidateTags')
            ->with([SalesChannelDomainResolver::CACHE_TAG])
            ->willReturn(true);

        $invalidator = new SalesChannelDomainResolverCacheInvalidator($cache);
        $invalidator->invalidate($this->createMock(\Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent::class));
    }

    /**
     * @param list<SalesChannelDomainEntity> $domains
     *
     * @return EntityRepository<SalesChannelDomainCollection>
     */
    private function domainRepository(array $domains, ?\Closure $assertCriteria = null): EntityRepository
    {
        /** @var EntityRepository<SalesChannelDomainCollection>&MockObject $repository */
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')
            ->willReturnCallback(function (Criteria $criteria, Context $context) use ($domains, $assertCriteria): EntitySearchResult {
                $assertCriteria?->__invoke($criteria);

                return $this->searchResult($domains, $criteria, $context);
            });

        return $repository;
    }

    /**
     * @param array<string, string> $profileDomains
     */
    private function profileDomains(array $profileDomains): UcpConfigRepositoryInterface
    {
        $repository = $this->createMock(UcpConfigRepositoryInterface::class);
        $repository->method('profileDomains')->willReturn($profileDomains);

        return $repository;
    }

    /**
     * @param list<SalesChannelDomainEntity> $domains
     *
     * @return EntitySearchResult<SalesChannelDomainCollection>
     */
    private function searchResult(array $domains, Criteria $criteria, Context $context): EntitySearchResult
    {
        $collection = new SalesChannelDomainCollection($domains);

        return new EntitySearchResult(
            'sales_channel_domain',
            $collection->count(),
            $collection,
            null,
            $criteria,
            $context,
        );
    }

    private function domain(string $id, string $salesChannelId, string $url): SalesChannelDomainEntity
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setId($id);
        $domain->setSalesChannelId($salesChannelId);
        $domain->setLanguageId('language-'.$id);
        $domain->setCurrencyId('currency-'.$id);
        $domain->setUrl($url);

        return $domain;
    }
}
