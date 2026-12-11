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
use Shopware\Storefront\Framework\Routing\Exception\SalesChannelMappingException;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Http\ProfileDomainRequestTransformer;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[CoversClass(ProfileDomainRequestTransformer::class)]
final class ProfileDomainRequestTransformerTest extends TestCase
{
    private const SALES_CHANNEL_ID = '0191aaaaaaaa7000aaaaaaaaaaaaaaaa';

    /**
     * @var array<string, string>
     */
    private array $profileDomains = [self::SALES_CHANNEL_ID => 'https://frontend.example'];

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

        return new ProfileDomainRequestTransformer($inner, new SalesChannelDomainResolver($domainRepository, null, $configRepository));
    }
}
