<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Provider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductListRoute;
use Shopware\Core\Content\Product\SalesChannel\Detail\AbstractProductDetailRoute;
use Shopware\Core\Content\Product\SalesChannel\Search\AbstractProductSearchRoute;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Exception\InvalidUuidException;
use Shopware\Core\System\Currency\SalesChannel\AbstractCurrencyRoute;
use Shopware\Core\System\Language\SalesChannel\AbstractLanguageRoute;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway\Fixtures\StaticSalesChannelContextService;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCatalogGateway;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareProductMapper;
use Swag\AgenticCommerce\Ucp\Provider\ShopwareCatalogProvider;
use Swag\AgenticCommerce\Ucp\Provider\ShopwareRequestRejectedException;
use Swag\AgenticCommerce\Ucp\SalesChannel\ContextTokenGenerator;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelContextResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelLocaleSelector;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Catalog\CatalogLookupQuery;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\RequestContext;

/** @internal */
#[CoversClass(ShopwareCatalogProvider::class)]
final class ShopwareCatalogProviderTest extends TestCase
{
    /**
     * UCP product ids are free text, so the SDK's schema check lets `not-a-uuid` through, and
     * Shopware refuses it with a 400 when the DAL turns it into bytes.
     */
    #[Test]
    public function testALookupIdShopwareRefusesIsAnInvalidRequestRatherThanAnInternalError(): void
    {
        $listRoute = $this->createMock(AbstractProductListRoute::class);
        $listRoute->method('load')->willThrowException(new InvalidUuidException('not-a-uuid'));

        $provider = new ShopwareCatalogProvider($this->gateway($listRoute));

        try {
            $provider->lookup(new CatalogLookupQuery(['not-a-uuid']), $this->requestContext());
            self::fail('The lookup did not fail.');
        } catch (ShopwareRequestRejectedException $rejection) {
            self::assertSame('invalid_request', $rejection->ucpErrorCode());
            self::assertInstanceOf(InvalidUuidException::class, $rejection->getPrevious());
        }
    }

    private function gateway(AbstractProductListRoute $listRoute): ShopwareCatalogGateway
    {
        $configRepository = $this->createMock(UcpConfigRepositoryInterface::class);
        $configRepository->method('find')->willReturn(UcpConfig::fromArray(['catalogResultLimit' => 10]));

        return new ShopwareCatalogGateway(
            $this->contextResolver(),
            new ContextTokenGenerator(),
            new UcpConfigService($configRepository, $this->createMock(LegacyConfigStoreInterface::class)),
            $this->createMock(AbstractProductSearchRoute::class),
            $listRoute,
            $this->createMock(AbstractProductDetailRoute::class),
            new ShopwareProductMapper(),
        );
    }

    private function contextResolver(): SalesChannelContextResolver
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setId('domain-id');
        $domain->setUrl('https://shop.test');
        $domain->setSalesChannelId('sales-channel-id');
        $domain->setLanguageId('language-id');
        $domain->setCurrencyId('currency-id');

        /** @var EntityRepository<SalesChannelDomainCollection>&MockObject $domainRepository */
        $domainRepository = $this->createMock(EntityRepository::class);
        $domainRepository->method('search')->willReturn(new EntitySearchResult(
            'sales_channel_domain',
            1,
            new SalesChannelDomainCollection([$domain]),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        ));

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getSalesChannelId')->willReturn('sales-channel-id');

        $contextPersister = $this->createMock(SalesChannelContextPersister::class);
        $contextPersister->method('load')->willReturn([]);

        return new SalesChannelContextResolver(
            new RequestSalesChannelResolver(new SalesChannelDomainResolver($domainRepository), new RequestStack()),
            new StaticSalesChannelContextService($salesChannelContext),
            $contextPersister,
            new SalesChannelLocaleSelector($this->createMock(AbstractLanguageRoute::class), $this->createMock(AbstractCurrencyRoute::class)),
            $this->createMock(AbstractContextSwitchRoute::class),
        );
    }

    private function requestContext(): RequestContext
    {
        return new RequestContext(
            Transport::Rest,
            new HttpRequest('POST', 'https://shop.test/ucp/2026-08-25/catalog/lookup'),
            RuntimeConfig::builder('https://shop.test')->build(),
            'request-id',
        );
    }
}
