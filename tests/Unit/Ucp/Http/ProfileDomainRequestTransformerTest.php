<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Routing\RequestTransformerInterface;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Storefront\Framework\Routing\Exception\SalesChannelMappingException;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Http\ProfileDomainRequestTransformer;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelMaintenanceReader;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[CoversClass(ProfileDomainRequestTransformer::class)]
#[CoversClass(SalesChannelMaintenanceReader::class)]
final class ProfileDomainRequestTransformerTest extends TestCase
{
    private const SALES_CHANNEL_ID = '0191aaaaaaaa7000aaaaaaaaaaaaaaaa';

    /**
     * @var array<string, string>
     */
    private array $profileDomains = [self::SALES_CHANNEL_ID => 'https://frontend.example'];

    private bool $maintenance = false;

    /**
     * @var list<string>|null
     */
    private ?array $maintenanceIpWhitelist = null;

    /**
     * @var list<string>|null
     */
    private ?array $maintenanceIpAllowlist = null;

    public function testARequestTheStorefrontMapsIsHandedOnUnchanged(): void
    {
        $request = Request::create('https://shop.example/.well-known/ucp');
        $mapped = Request::create('https://shop.example/.well-known/ucp');
        $inner = $this->createMock(RequestTransformerInterface::class);
        $inner->method('transform')->with($request)->willReturn($mapped);

        static::assertSame($mapped, $this->transformer($inner)->transform($request));
    }

    public function testAUcpRouteOnAProfileDomainIsHandedOnAsARequestOfItsSalesChannel(): void
    {
        $transformed = $this->transformer($this->refusingInner())->transform(Request::create('https://frontend.example/ucp/v1/catalog/search', 'POST'));

        static::assertSame(self::SALES_CHANNEL_ID, $transformed->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID));
        static::assertTrue($transformed->attributes->get(SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST));
        static::assertSame('', $transformed->attributes->get(RequestTransformer::SALES_CHANNEL_BASE_URL));
        static::assertSame('https://frontend.example', $transformed->attributes->get(RequestTransformer::SALES_CHANNEL_ABSOLUTE_BASE_URL));
        static::assertSame('https://frontend.example', $transformed->attributes->get(RequestTransformer::STOREFRONT_URL));
        static::assertSame('/ucp/v1/catalog/search', $transformed->attributes->get(RequestTransformer::SALES_CHANNEL_RESOLVED_URI));
        static::assertFalse($transformed->attributes->has(SalesChannelRequest::ATTRIBUTE_DOMAIN_ID));
        static::assertTrue($transformed->attributes->get(ProfileDomainRequestTransformer::ATTRIBUTE_PROFILE_DOMAIN));
    }

    public function testTheMaintenanceOfTheSalesChannelIsSetAsOnARequestOfItsDomain(): void
    {
        $this->maintenance = true;
        $this->maintenanceIpWhitelist = ['192.0.2.10', '198.51.100.0/24'];

        $transformed = $this->transformer($this->refusingInner())->transform(Request::create('https://frontend.example/.well-known/ucp'));

        static::assertTrue($transformed->attributes->get(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE));
        static::assertSame('["192.0.2.10","198.51.100.0\\/24"]', $transformed->attributes->get('sw-maintenance-ip-whitelist'));
        if (\defined(SalesChannelRequest::class.'::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_ALLOWLIST')) {
            static::assertSame('["192.0.2.10","198.51.100.0\\/24"]', $transformed->attributes->get('sw-maintenance-ip-allowlist'));
        }
    }

    public function testTheAllowlistWinsOverTheDeprecatedWhitelistWhereBothExist(): void
    {
        if (!property_exists(SalesChannelEntity::class, 'maintenanceIpAllowlist')) {
            static::markTestSkipped('The allowlist field exists from Shopware 6.7.13 on.');
        }
        $this->maintenance = true;
        $this->maintenanceIpWhitelist = ['192.0.2.10'];
        $this->maintenanceIpAllowlist = ['203.0.113.7'];

        $transformed = $this->transformer($this->refusingInner())->transform(Request::create('https://frontend.example/.well-known/ucp'));

        static::assertSame('["203.0.113.7"]', $transformed->attributes->get('sw-maintenance-ip-allowlist'));
        static::assertSame('["203.0.113.7"]', $transformed->attributes->get('sw-maintenance-ip-whitelist'));
    }

    public function testASalesChannelOutOfMaintenanceIsSetAsSuch(): void
    {
        $transformed = $this->transformer($this->refusingInner())->transform(Request::create('https://frontend.example/.well-known/ucp'));

        static::assertFalse($transformed->attributes->get(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE));
        static::assertNull($transformed->attributes->get('sw-maintenance-ip-whitelist'));
    }

    public function testARequestTheStorefrontMapsIsNotMarkedAsOneOfAProfileDomain(): void
    {
        $inner = $this->createMock(RequestTransformerInterface::class);
        $inner->method('transform')->willReturnArgument(0);

        $transformed = $this->transformer($inner)->transform(Request::create('https://shop.example/.well-known/ucp'));

        static::assertFalse($transformed->attributes->has(ProfileDomainRequestTransformer::ATTRIBUTE_PROFILE_DOMAIN));
    }

    public function testEveryUcpDiscoveryRouteIsHandedOn(): void
    {
        $transformer = $this->transformer($this->refusingInner());

        foreach (['/.well-known/ucp', '/.well-known/ucp/2026-04-08', '/.well-known/agent-card.json', '/.well-known/oauth-authorization-server', '/.well-known/oauth-protected-resource'] as $path) {
            static::assertSame(self::SALES_CHANNEL_ID, $transformer->transform(Request::create('https://frontend.example'.$path))->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID), $path);
        }
    }

    public function testAnotherRouteOnAProfileDomainStaysRefused(): void
    {
        $this->expectException(SalesChannelMappingException::class);

        $this->transformer($this->refusingInner())->transform(Request::create('https://frontend.example/account/login'));
    }

    public function testAUcpRouteOnAHostNoSalesChannelClaimsStaysRefused(): void
    {
        $this->expectException(SalesChannelMappingException::class);

        $this->transformer($this->refusingInner())->transform(Request::create('https://unknown.example/.well-known/ucp'));
    }

    public function testAProfileDomainTwoSalesChannelsConfigureStaysRefused(): void
    {
        $this->profileDomains['0191bbbbbbbb7000bbbbbbbbbbbbbbbb'] = 'https://frontend.example';

        $this->expectException(SalesChannelMappingException::class);

        $this->transformer($this->refusingInner())->transform(Request::create('https://frontend.example/.well-known/ucp'));
    }

    public function testInheritableAttributesComeFromTheDecoratedTransformer(): void
    {
        $request = Request::create('https://shop.example/');
        $inner = $this->createMock(RequestTransformerInterface::class);
        $inner->method('extractInheritableAttributes')->with($request)->willReturn(['sw-sales-channel-id' => self::SALES_CHANNEL_ID]);

        static::assertSame(['sw-sales-channel-id' => self::SALES_CHANNEL_ID], $this->transformer($inner)->extractInheritableAttributes($request));
    }

    private function refusingInner(): RequestTransformerInterface
    {
        $inner = $this->createMock(RequestTransformerInterface::class);
        $inner->method('transform')->willReturnCallback(static function (Request $request): Request {
            throw new SalesChannelMappingException($request->getUri());
        });

        return $inner;
    }

    private function transformer(RequestTransformerInterface $inner): ProfileDomainRequestTransformer
    {
        $domainRepository = $this->createMock(EntityRepository::class);
        // No sales channel has a domain on these hosts.
        $domainRepository->method('search')->willReturnCallback(static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
            'sales_channel_domain',
            0,
            new SalesChannelDomainCollection(),
            null,
            $criteria,
            $context,
        ));
        $configRepository = $this->createMock(UcpConfigRepositoryInterface::class);
        $configRepository->method('profileDomains')->willReturnCallback(fn (): array => $this->profileDomains);

        $salesChannelRepository = $this->createMock(EntityRepository::class);
        $salesChannelRepository->method('search')->willReturnCallback(function (Criteria $criteria, Context $context): EntitySearchResult {
            $salesChannel = new SalesChannelEntity();
            $salesChannel->setId(self::SALES_CHANNEL_ID);
            $salesChannel->assign(['maintenance' => $this->maintenance, 'maintenanceIpWhitelist' => $this->maintenanceIpWhitelist]);
            if (null !== $this->maintenanceIpAllowlist) {
                $salesChannel->assign(['maintenanceIpAllowlist' => $this->maintenanceIpAllowlist]);
            }

            return new EntitySearchResult('sales_channel', 1, new SalesChannelCollection([$salesChannel]), null, $criteria, $context);
        });

        return new ProfileDomainRequestTransformer(
            $inner,
            new SalesChannelDomainResolver($domainRepository, null, $configRepository),
            new SalesChannelMaintenanceReader($salesChannelRepository),
        );
    }
}
