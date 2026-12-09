<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\System\SalesChannel\SalesChannelTypeClassification;
use Swag\AgenticCommerce\Tests\Unit\System\SalesChannel\Fixtures\StaticSalesChannelTypeResolver;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigurationResolver;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Http\PathPrefixRestorer;
use Swag\AgenticCommerce\Ucp\Mcp\StoreApiMcpSalesChannel;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Enum\SignaturePolicy;
use Ucp\Sdk\Model\Http\HttpRequest;

/** @internal */
#[CoversClass(ShopwareRuntimeConfigurationResolver::class)]
final class ShopwareRuntimeConfigurationResolverTest extends TestCase
{
    #[Test]
    public function testItResolvesThePathPrefixedChannelOfTheRequestCoreTransformed(): void
    {
        $cartRequestWithStrippedPrefix = Request::create('https://shop.example/ucp/v1/carts', Request::METHOD_POST);
        $cartRequestWithStrippedPrefix->attributes->set(RequestTransformer::ORIGINAL_REQUEST_URI, '/de/ucp/v1/carts');

        $runtimeConfiguration = $this->resolver($cartRequestWithStrippedPrefix)
            ->resolve(new HttpRequest('POST', 'https://shop.example/ucp/v1/carts', [], [], ''));

        static::assertSame('sales-channel-de', $runtimeConfiguration->tenantIdentifier);
        static::assertSame('https://shop.example/de', $runtimeConfiguration->baseUri);
    }

    #[Test]
    public function testItResolvesThePathPrefixedChannelOfTheMainRequestWhileASubRequestIsCurrent(): void
    {
        $mcpRequestWithStrippedPrefix = Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST);
        $mcpRequestWithStrippedPrefix->attributes->set(RequestTransformer::ORIGINAL_REQUEST_URI, '/de/ucp/mcp');

        $mainRequestChannelConfiguration = $this->resolver($mcpRequestWithStrippedPrefix, Request::create('https://shop.example/store-api/_mcp', Request::METHOD_POST))
            ->resolve(new HttpRequest('POST', 'https://shop.example/ucp/mcp', [], [], ''));

        static::assertSame('sales-channel-de', $mainRequestChannelConfiguration->tenantIdentifier);
    }

    #[Test]
    public function testItIgnoresTheOriginalUriOfAnotherRequestOnTheStack(): void
    {
        $unrelatedRequest = Request::create('https://shop.example/checkout');
        $unrelatedRequest->attributes->set(RequestTransformer::ORIGINAL_REQUEST_URI, '/de/checkout');

        $runtimeConfiguration = $this->resolver($unrelatedRequest)
            ->resolve(new HttpRequest('POST', 'https://shop.example/ucp/v1/carts', [], [], ''));

        static::assertSame('sales-channel-root', $runtimeConfiguration->tenantIdentifier);
        static::assertSame('https://shop.example', $runtimeConfiguration->baseUri);
    }

    #[Test]
    public function testItResolvesTheSalesChannelOfTheStoreApiKeyWhenTheHostNamesAnotherOne(): void
    {
        $headlessChannel = $this->salesChannel('sales-channel-headless');
        $headlessChannel->setDomains(new SalesChannelDomainCollection([
            $this->domain('domain-headless', 'sales-channel-headless', 'https://headless.example'),
        ]));

        $runtimeConfiguration = $this->resolver($this->storeApiMcpRequest('sales-channel-headless'), storeApiSalesChannel: $headlessChannel)
            ->resolve(new HttpRequest('POST', 'https://shop.example/store-api/_mcp?toolsets=ucp', [], [], ''));

        static::assertSame('sales-channel-headless', $runtimeConfiguration->tenantIdentifier);
        static::assertSame(SignaturePolicy::Log, $runtimeConfiguration->signaturePolicy);
        static::assertSame('https://headless.example', $runtimeConfiguration->baseUri);
        static::assertSame(['headless.example'], $runtimeConfiguration->allowedProfileHosts);
    }

    #[Test]
    public function testItKeepsTheDomainOfTheRequestWhenItBelongsToTheSalesChannelOfTheStoreApiKey(): void
    {
        $runtimeConfiguration = $this->resolver($this->storeApiMcpRequest('sales-channel-root'))
            ->resolve(new HttpRequest('POST', 'https://shop.example/store-api/_mcp?toolsets=ucp', [], [], ''));

        static::assertSame('sales-channel-root', $runtimeConfiguration->tenantIdentifier);
        static::assertSame('https://shop.example', $runtimeConfiguration->baseUri);
    }

    #[Test]
    public function testItLendsNoHostToAStoreApiSalesChannelWithoutADomain(): void
    {
        $runtimeConfiguration = $this->resolver($this->storeApiMcpRequest('sales-channel-headless'), storeApiSalesChannel: $this->salesChannel('sales-channel-headless'))
            ->resolve(new HttpRequest('POST', 'https://shop.example/store-api/_mcp?toolsets=ucp', [], [], ''));

        static::assertSame('sales-channel-headless', $runtimeConfiguration->tenantIdentifier);
        static::assertSame('', $runtimeConfiguration->baseUri);
        static::assertSame([], $runtimeConfiguration->allowedProfileHosts);
    }

    private function resolver(Request $mainRequest, ?Request $subRequest = null, ?SalesChannelEntity $storeApiSalesChannel = null): ShopwareRuntimeConfigurationResolver
    {
        $ucpConfigRepository = $this->createStub(UcpConfigRepositoryInterface::class);
        $ucpConfigRepository->method('find')->willReturnCallback(
            static fn (string $salesChannelId): UcpConfig => new UcpConfig(active: true, signaturePolicy: 'sales-channel-headless' === $salesChannelId ? 'log' : 'strict'),
        );

        /** @var StaticEntityRepository<SalesChannelDomainCollection> $domainRepository */
        $domainRepository = new StaticEntityRepository([new SalesChannelDomainCollection([
            $this->domain('domain-root', 'sales-channel-root', 'https://shop.example'),
            $this->domain('domain-de', 'sales-channel-de', 'https://shop.example/de'),
        ])]);

        $requestStack = new RequestStack();
        $requestStack->push($mainRequest);
        if (null !== $subRequest) {
            $requestStack->push($subRequest);
        }

        /** @var StaticEntityRepository<SalesChannelCollection> $salesChannelRepository */
        $salesChannelRepository = new StaticEntityRepository(null === $storeApiSalesChannel ? [] : [new SalesChannelCollection([$storeApiSalesChannel])]);
        $configService = new UcpConfigService($ucpConfigRepository, $this->createStub(LegacyConfigStoreInterface::class));

        return new ShopwareRuntimeConfigurationResolver(
            $configService,
            new SalesChannelDomainResolver($domainRepository),
            new ShopwareVersionDetector('6.7.0.0'),
            new PathPrefixRestorer($requestStack),
            new StoreApiMcpSalesChannel($requestStack, $configService),
            new SalesChannelViewProvider($salesChannelRepository, new StaticSalesChannelTypeResolver(SalesChannelTypeClassification::Storefront)),
        );
    }

    private function storeApiMcpRequest(string $authenticatedSalesChannelId): Request
    {
        $request = Request::create('https://shop.example/store-api/_mcp?toolsets=ucp', Request::METHOD_POST);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, $authenticatedSalesChannelId);

        return $request;
    }

    private function salesChannel(string $id): SalesChannelEntity
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($id);

        return $salesChannel;
    }

    private function domain(string $id, string $salesChannelId, string $url): SalesChannelDomainEntity
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setId($id);
        $domain->setSalesChannelId($salesChannelId);
        $domain->setLanguageId('language-id');
        $domain->setCurrencyId('currency-id');
        $domain->setUrl($url);

        return $domain;
    }
}
