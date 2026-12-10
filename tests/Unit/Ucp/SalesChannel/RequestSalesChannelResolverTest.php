<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[CoversClass(RequestSalesChannelResolver::class)]
final class RequestSalesChannelResolverTest extends TestCase
{
    private const STOREFRONT = 'sales-channel-storefront';
    private const HEADLESS = 'sales-channel-headless';
    private const NO_DOMAIN = 'sales-channel-without-domain';

    private RequestStack $requestStack;

    private RequestSalesChannelResolver $resolver;

    protected function setUp(): void
    {
        $domains = [
            $this->domain('domain-storefront', self::STOREFRONT, 'https://shop.example'),
            $this->domain('domain-headless', self::HEADLESS, 'https://headless.example'),
            $this->domain('domain-headless-de', self::HEADLESS, 'https://headless.example/de'),
        ];

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(static function (Criteria $criteria, Context $context) use ($domains): EntitySearchResult {
            $filter = $criteria->getFilters()[0] ?? null;
            if ($filter instanceof EqualsFilter) {
                $domains = array_values(array_filter($domains, static fn (SalesChannelDomainEntity $domain): bool => $domain->getSalesChannelId() === $filter->getValue()));
            }
            $collection = new SalesChannelDomainCollection($domains);

            return new EntitySearchResult('sales_channel_domain', $collection->count(), $collection, null, $criteria, $context);
        });

        $this->requestStack = new RequestStack();
        $this->resolver = new RequestSalesChannelResolver(new SalesChannelDomainResolver($repository), $this->requestStack);
    }

    public function testOutsideARequestTheHostSelectsTheSalesChannel(): void
    {
        static::assertSame(self::STOREFRONT, $this->resolver->resolve('https://shop.example/ucp/v1/checkout-sessions')?->salesChannelId);
    }

    public function testOnAnotherRouteTheHostSelectsTheSalesChannelWhateverTheAccessKey(): void
    {
        $this->requestStack->push($this->request('/ucp/mcp', self::HEADLESS));

        static::assertSame(self::STOREFRONT, $this->resolver->resolve('https://shop.example/ucp/mcp')?->salesChannelId);
    }

    public function testOnStoreApiMcpTheHostOfTheAccessKeysSalesChannelKeepsItsDomain(): void
    {
        $this->requestStack->push($this->request('/store-api/_mcp', self::STOREFRONT));

        $resolution = $this->resolver->resolve('https://shop.example/store-api/_mcp');

        static::assertSame(self::STOREFRONT, $resolution?->salesChannelId);
        static::assertSame('domain-storefront', $resolution->domainId);
    }

    public function testOnStoreApiMcpTheHostOfAnotherSalesChannelDoesNotSelectIt(): void
    {
        $this->requestStack->push($this->request('/store-api/_mcp', self::HEADLESS));

        $resolution = $this->resolver->resolve('https://shop.example/store-api/_mcp');

        static::assertSame(self::HEADLESS, $resolution?->salesChannelId);
        static::assertSame('domain-headless', $resolution->domainId);
        static::assertSame('https://headless.example', $resolution->baseUrl);
    }

    public function testOnStoreApiMcpAHostOfNoSalesChannelFallsBackToADomainOfTheAccessKeysSalesChannel(): void
    {
        $this->requestStack->push($this->request('/store-api/_mcp', self::STOREFRONT));

        static::assertSame('https://shop.example', $this->resolver->resolve('https://api.example/store-api/_mcp')?->baseUrl);
    }

    public function testOnStoreApiMcpTheStoreApiLanguageAndCurrencySelectTheDomainOfTheAccessKeysSalesChannel(): void
    {
        $request = $this->request('/store-api/_mcp', self::HEADLESS);
        $request->headers->set(PlatformRequest::HEADER_LANGUAGE_ID, 'language-domain-headless-de');
        $request->headers->set(PlatformRequest::HEADER_CURRENCY_ID, 'currency-domain-headless-de');
        $this->requestStack->push($request);

        static::assertSame('https://headless.example/de', $this->resolver->resolve('https://api.example/store-api/_mcp')?->baseUrl);
    }

    public function testOnStoreApiMcpASalesChannelWithoutADomainResolvesWithoutOne(): void
    {
        $this->requestStack->push($this->request('/store-api/_mcp', self::NO_DOMAIN));

        $resolution = $this->resolver->resolve('https://shop.example/store-api/_mcp');

        static::assertSame(self::NO_DOMAIN, $resolution?->salesChannelId);
        static::assertSame('', $resolution->baseUrl);
        static::assertNull($resolution->domainId);
        static::assertNull($resolution->languageId);
        static::assertNull($resolution->currencyId);
    }

    private function request(string $path, string $salesChannelId): Request
    {
        $request = Request::create('https://shop.example'.$path, 'POST');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, $salesChannelId);

        return $request;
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
