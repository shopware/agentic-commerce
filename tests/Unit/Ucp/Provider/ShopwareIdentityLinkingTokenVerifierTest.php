<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Provider;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\SalesChannel\AbstractCurrencyRoute;
use Shopware\Core\System\Language\SalesChannel\AbstractLanguageRoute;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway\Fixtures\StaticSalesChannelContextService;
use Swag\AgenticCommerce\Ucp\Identity\DoctrineDbalUcpOAuthStore;
use Swag\AgenticCommerce\Ucp\Provider\ShopwareIdentityLinkingTokenVerifier;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelContextResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelLocaleSelector;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Capability\BuyerIdentity;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Domain\Profile\PlatformProfile;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\RequestContext;

/** @internal */
#[CoversClass(ShopwareIdentityLinkingTokenVerifier::class)]
final class ShopwareIdentityLinkingTokenVerifierTest extends TestCase
{
    private const SALES_CHANNEL_ID = '0190a5f0c0de7000a000000000000001';
    private const CUSTOMER_ID = '0190a5f0c0de7000b000000000000001';
    private const CLIENT_ID = 'https://agent.example/profile.json';

    /**
     * The stored access token row the store finds, or false for an unknown or expired token.
     *
     * @var array<string, string>|false
     */
    private array|false $storedToken = [
        'client_id' => self::CLIENT_ID,
        'subject' => self::CUSTOMER_ID,
        'scope' => 'dev.ucp.shopping.order:read dev.ucp.shopping.cart:manage',
    ];

    /**
     * @var array<string, mixed>
     */
    private array $lookup = [];

    private ShopwareIdentityLinkingTokenVerifier $verifier;

    protected function setUp(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturnCallback(function (string $sql, array $params): array|false {
            $this->lookup = $params;

            return $this->storedToken;
        });

        $domain = new SalesChannelDomainEntity();
        $domain->setId('domain-id');
        $domain->setUrl('https://shop.test');
        $domain->setSalesChannelId(self::SALES_CHANNEL_ID);
        $domain->setLanguageId('language-id');
        $domain->setCurrencyId('currency-id');

        $domains = $this->createMock(EntityRepository::class);
        $domains->method('search')->willReturn(new EntitySearchResult(
            'sales_channel_domain',
            1,
            new SalesChannelDomainCollection([$domain]),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        ));

        $this->verifier = new ShopwareIdentityLinkingTokenVerifier(
            new SalesChannelContextResolver(
                new RequestSalesChannelResolver(new SalesChannelDomainResolver($domains), new RequestStack()),
                new StaticSalesChannelContextService($this->createMock(SalesChannelContext::class)),
                $this->createMock(SalesChannelContextPersister::class),
                new SalesChannelLocaleSelector($this->createMock(AbstractLanguageRoute::class), $this->createMock(AbstractCurrencyRoute::class)),
                $this->createMock(AbstractContextSwitchRoute::class),
            ),
            new DoctrineDbalUcpOAuthStore($connection),
        );
    }

    #[Test]
    public function testAStoredTokenOfTheRequestingPlatformStandsForItsBuyerAndScopes(): void
    {
        static::assertEquals(
            new BuyerIdentity(self::CUSTOMER_ID, self::CLIENT_ID, ['dev.ucp.shopping.order:read', 'dev.ucp.shopping.cart:manage']),
            $this->verifier->verifyAccessToken('ucp_access_token', $this->context('https://agent.example/other-profile.json')),
        );
        static::assertSame(hash('sha256', 'ucp_access_token', true), $this->lookup['tokenHash']);
        static::assertSame(Uuid::fromHexToBytes(self::SALES_CHANNEL_ID), $this->lookup['salesChannelId']);
    }

    #[Test]
    public function testAnUnknownOrExpiredTokenIsRefused(): void
    {
        $this->storedToken = false;

        static::assertNull($this->verifier->verifyAccessToken('ucp_access_token', $this->context(self::CLIENT_ID)));
    }

    #[Test]
    public function testATokenIssuedToAnotherPlatformIsRefused(): void
    {
        static::assertNull($this->verifier->verifyAccessToken('ucp_access_token', $this->context('https://other-agent.example/profile.json')));
    }

    #[Test]
    public function testATokenPresentedFromAnotherPortOfTheSameHostIsRefused(): void
    {
        static::assertNull($this->verifier->verifyAccessToken('ucp_access_token', $this->context('https://agent.example:8443/profile.json')));
    }

    #[Test]
    public function testARequestWithoutAPlatformProfileCannotProveWhoItIsAndIsRefused(): void
    {
        static::assertNull($this->verifier->verifyAccessToken('ucp_access_token', $this->context(null)));
    }

    private function context(?string $platformProfileUri): RequestContext
    {
        $context = new RequestContext(
            Transport::Rest,
            new HttpRequest('GET', 'https://shop.test/ucp/2026-08-25/orders/1', []),
            RuntimeConfig::builder('https://shop.test')->withTenantId(self::SALES_CHANNEL_ID)->build(),
            'request-id',
        );

        if (null === $platformProfileUri) {
            return $context;
        }

        return $context->withAttribute(RequestContext::ATTR_PLATFORM_PROFILE, new PlatformProfile($platformProfileUri, '2026-08-25'));
    }
}
