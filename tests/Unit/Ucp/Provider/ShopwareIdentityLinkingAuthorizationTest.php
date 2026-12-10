<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Provider;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerEntity;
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
use Swag\AgenticCommerce\Ucp\Identity\UcpOAuthScopeRegistry;
use Swag\AgenticCommerce\Ucp\Provider\ShopwareIdentityLinkingAuthorization;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelContextResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelLocaleSelector;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Capability\OAuthAuthorizationDecision;
use Ucp\Sdk\Domain\Capability\OAuthAuthorizationRequest;
use Ucp\Sdk\Domain\Capability\OAuthClientCredentials;
use Ucp\Sdk\Domain\Capability\OAuthGrant;
use Ucp\Sdk\Domain\Capability\OAuthRefreshRequest;
use Ucp\Sdk\Domain\Capability\OAuthRevocationRequest;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Enum\OAuthClientAuthMethod;
use Ucp\Sdk\Enum\OAuthRevocationOutcome;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\RequestContext;

/** @internal */
#[CoversClass(ShopwareIdentityLinkingAuthorization::class)]
final class ShopwareIdentityLinkingAuthorizationTest extends TestCase
{
    private const SALES_CHANNEL_ID = '0190a5f0c0de7000a000000000000001';
    private const OTHER_SALES_CHANNEL_ID = '0190a5f0c0de7000a000000000000002';
    private const CUSTOMER_ID = '0190a5f0c0de7000b000000000000001';
    private const CLIENT_ID = 'https://agent.example/profile.json';

    private bool $loggedIn = true;

    private string $customerSalesChannelId = self::SALES_CHANNEL_ID;

    /**
     * The row the store reads for a presented refresh or access token; false for an unknown token.
     *
     * @var array<string, mixed>|false
     */
    private array|false $storedRow = false;

    /**
     * @var list<array{table: string, row: array<string, mixed>}>
     */
    private array $inserts = [];

    /**
     * @var list<string>
     */
    private array $statements = [];

    private ShopwareIdentityLinkingAuthorization $authorization;

    protected function setUp(): void
    {
        $customer = new CustomerEntity();
        $customer->setId(self::CUSTOMER_ID);

        $salesChannelContext = $this->createMock(SalesChannelContext::class);
        $salesChannelContext->method('getCustomer')->willReturnCallback(fn (): ?CustomerEntity => $this->loggedIn ? $customer : null);
        $salesChannelContext->method('getSalesChannelId')->willReturnCallback(fn (): string => $this->customerSalesChannelId);

        $connection = $this->createMock(Connection::class);
        $connection->method('insert')->willReturnCallback(function (string $table, array $row): int {
            $this->inserts[] = ['table' => $table, 'row' => $row];

            return 1;
        });
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $callback): mixed => $callback());
        $connection->method('fetchAssociative')->willReturnCallback(fn (): array|false => $this->storedRow);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql): int {
            $this->statements[] = $sql;

            return 1;
        });

        $this->authorization = new ShopwareIdentityLinkingAuthorization(
            new SalesChannelContextResolver(
                new RequestSalesChannelResolver(new SalesChannelDomainResolver($this->domainRepository()), new RequestStack()),
                new StaticSalesChannelContextService($salesChannelContext),
                $this->createMock(SalesChannelContextPersister::class),
                new SalesChannelLocaleSelector($this->createMock(AbstractLanguageRoute::class), $this->createMock(AbstractCurrencyRoute::class)),
                $this->createMock(AbstractContextSwitchRoute::class),
            ),
            new DoctrineDbalUcpOAuthStore($connection),
            new UcpOAuthScopeRegistry(),
        );
    }

    #[Test]
    #[DataProvider('redirectUris')]
    public function testARedirectUriIsAllowedOnlyOnTheOriginOfTheClientProfile(string $clientId, string $redirectUri, bool $allowed): void
    {
        static::assertSame($allowed, $this->authorization->isRedirectUriAllowed($clientId, $redirectUri, $this->context()));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function redirectUris(): iterable
    {
        yield 'same origin' => [self::CLIENT_ID, 'https://agent.example/callback?x=1', true];
        yield 'same origin with explicit default port and other case' => [self::CLIENT_ID, 'https://AGENT.example:443/callback', true];
        yield 'other host' => [self::CLIENT_ID, 'https://evil.example/callback', false];
        yield 'subdomain of the client host' => [self::CLIENT_ID, 'https://cb.agent.example/callback', false];
        yield 'other port' => [self::CLIENT_ID, 'https://agent.example:8443/callback', false];
        yield 'plain http on the client host' => [self::CLIENT_ID, 'http://agent.example/callback', false];
        yield 'userinfo in the redirect' => [self::CLIENT_ID, 'https://agent.example@evil.example/callback', false];
        yield 'custom scheme' => [self::CLIENT_ID, 'app://agent.example/callback', false];
        yield 'client id that is not a URL' => ['agent', 'https://agent.example/callback', false];
        yield 'client id over plain http' => ['http://agent.example/profile.json', 'http://agent.example/callback', false];
        yield 'local client to http localhost' => ['https://localhost/profile.json', 'http://localhost:8080/callback', true];
        yield 'remote client to http localhost' => [self::CLIENT_ID, 'http://localhost:8080/callback', false];
    }

    #[Test]
    public function testTheLoggedInCustomerOfTheChannelIsGrantedTheRequestedScope(): void
    {
        static::assertEquals(
            OAuthAuthorizationDecision::granted(self::CUSTOMER_ID, 'dev.ucp.shopping.order:read'),
            $this->authorization->authorize($this->authorizationRequest('dev.ucp.shopping.order:read'), $this->context(['sw-context-token' => 'customer-token'])),
        );
    }

    #[Test]
    public function testARequestWithoutScopeIsGrantedTheCoreScopes(): void
    {
        $decision = $this->authorization->authorize($this->authorizationRequest(''), $this->context(['sw-context-token' => 'customer-token']));

        static::assertSame('dev.ucp.shopping.cart:manage dev.ucp.shopping.order:read dev.ucp.shopping.order:manage', $decision->scope);
    }

    #[Test]
    public function testAnUnsupportedScopeIsRefusedAsInvalidScope(): void
    {
        $decision = $this->authorization->authorize($this->authorizationRequest('dev.ucp.shopping.order:delete'), $this->context(['sw-context-token' => 'customer-token']));

        static::assertSame('invalid_scope', $decision->error);
        static::assertFalse($decision->isGranted());
    }

    #[Test]
    public function testARequestWithoutContextTokenIsRefused(): void
    {
        $decision = $this->authorization->authorize($this->authorizationRequest(''), $this->context());

        static::assertSame('access_denied', $decision->error);
    }

    #[Test]
    public function testAGuestSessionIsRefused(): void
    {
        $this->loggedIn = false;

        $decision = $this->authorization->authorize($this->authorizationRequest(''), $this->context(['sw-context-token' => 'guest-token']));

        static::assertSame('access_denied', $decision->error);
    }

    #[Test]
    public function testASessionOfAnotherSalesChannelIsRefused(): void
    {
        $this->customerSalesChannelId = self::OTHER_SALES_CHANNEL_ID;

        $decision = $this->authorization->authorize($this->authorizationRequest(''), $this->context(['sw-context-token' => 'customer-token']));

        static::assertSame('access_denied', $decision->error);
    }

    #[Test]
    public function testAPublicClientAuthenticatesWithItsHttpsClientId(): void
    {
        static::assertSame(
            self::CLIENT_ID,
            $this->authorization->authenticateClient(new OAuthClientCredentials(OAuthClientAuthMethod::None, self::CLIENT_ID), $this->context()),
        );
    }

    #[Test]
    public function testAClientIdOverPlainHttpDoesNotAuthenticate(): void
    {
        static::assertNull($this->authorization->authenticateClient(new OAuthClientCredentials(OAuthClientAuthMethod::None, 'http://agent.example/profile.json'), $this->context()));
    }

    #[Test]
    public function testAClientSecretDoesNotAuthenticateBecauseNoClientHasOne(): void
    {
        static::assertNull($this->authorization->authenticateClient(new OAuthClientCredentials(OAuthClientAuthMethod::ClientSecretPost, self::CLIENT_ID, 'secret'), $this->context()));
    }

    #[Test]
    public function testTokensAreStoredForTheSalesChannelWithARefreshToken(): void
    {
        $response = $this->authorization->issueTokens(new OAuthGrant(self::CUSTOMER_ID, self::CLIENT_ID, 'dev.ucp.shopping.order:read'), $this->context());

        static::assertNotNull($response->refreshToken);
        static::assertSame(hash('sha256', $response->refreshToken, true), $this->inserts[0]['row']['token_hash']);
        static::assertSame(3600, $response->expiresIn);
        static::assertSame('dev.ucp.shopping.order:read', $response->scope);

        $accessToken = array_values(array_filter($this->inserts, static fn (array $insert): bool => 'swag_agentic_commerce_ucp_oauth_access_token' === $insert['table']));
        static::assertCount(1, $accessToken);
        static::assertSame(Uuid::fromHexToBytes(self::SALES_CHANNEL_ID), $accessToken[0]['row']['sales_channel_id']);
        static::assertSame(self::CLIENT_ID, $accessToken[0]['row']['client_id']);
        static::assertSame(self::CUSTOMER_ID, $accessToken[0]['row']['subject']);
        static::assertSame(hash('sha256', $response->accessToken, true), $accessToken[0]['row']['token_hash']);
    }

    #[Test]
    public function testARefreshTokenOfTheClientIsRotatedIntoANewTokenSet(): void
    {
        $this->storedRow = $this->refreshTokenRow('dev.ucp.shopping.cart:manage dev.ucp.shopping.order:read');

        $response = $this->authorization->refreshTokens(new OAuthRefreshRequest('ucp_refresh_existing', self::CLIENT_ID, 'dev.ucp.shopping.order:read'), $this->context());

        static::assertNotNull($response);
        static::assertNotNull($response->refreshToken);
        static::assertSame('dev.ucp.shopping.order:read', $response->scope);
        static::assertSame(Uuid::fromHexToBytes(self::SALES_CHANNEL_ID), $this->inserts[0]['row']['sales_channel_id']);
    }

    #[Test]
    public function testARefreshWithAnEmptyScopeKeepsTheGrantedScope(): void
    {
        $this->storedRow = $this->refreshTokenRow('dev.ucp.shopping.order:read');

        $response = $this->authorization->refreshTokens(new OAuthRefreshRequest('ucp_refresh_existing', self::CLIENT_ID, ' '), $this->context());

        static::assertSame('dev.ucp.shopping.order:read', $response?->scope);
    }

    #[Test]
    public function testAnotherClientsRefreshTokenIsRefused(): void
    {
        $this->storedRow = $this->refreshTokenRow('dev.ucp.shopping.order:read');

        static::assertNull($this->authorization->refreshTokens(new OAuthRefreshRequest('ucp_refresh_existing', 'https://other-agent.example/profile.json'), $this->context()));
        static::assertSame([], $this->inserts);
    }

    #[Test]
    public function testRevokingATokenOfTheClientIsReportedAsRevoked(): void
    {
        $this->storedRow = ['client_id' => self::CLIENT_ID, 'subject' => self::CUSTOMER_ID];

        static::assertSame(
            OAuthRevocationOutcome::Revoked,
            $this->authorization->revokeToken(new OAuthRevocationRequest('ucp_refresh_existing', self::CLIENT_ID, 'refresh_token'), $this->context()),
        );
        static::assertNotSame([], $this->statements);
    }

    #[Test]
    public function testRevokingAnotherClientsTokenIsReportedAndChangesNothing(): void
    {
        $this->storedRow = ['client_id' => 'https://other-agent.example/profile.json', 'subject' => self::CUSTOMER_ID];

        static::assertSame(
            OAuthRevocationOutcome::IssuedToAnotherClient,
            $this->authorization->revokeToken(new OAuthRevocationRequest('ucp_refresh_existing', self::CLIENT_ID), $this->context()),
        );
        static::assertSame([], $this->statements);
    }

    /**
     * @return array<string, mixed>
     */
    private function refreshTokenRow(string $scope): array
    {
        return [
            'sales_channel_id' => self::SALES_CHANNEL_ID,
            'client_id' => self::CLIENT_ID,
            'subject' => self::CUSTOMER_ID,
            'scope' => $scope,
            'expires_at' => time() + 60,
            'revoked_at' => null,
        ];
    }

    private function authorizationRequest(string $scope): OAuthAuthorizationRequest
    {
        return new OAuthAuthorizationRequest(self::CLIENT_ID, 'https://agent.example/callback', $scope, 'state');
    }

    /**
     * @param array<string, string> $headers
     */
    private function context(array $headers = []): RequestContext
    {
        return new RequestContext(
            Transport::Rest,
            new HttpRequest('GET', 'https://shop.test/ucp/v1/oauth/authorize', $headers),
            RuntimeConfig::builder('https://shop.test')->withTenantId(self::SALES_CHANNEL_ID)->build(),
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
        $domain->setUrl('https://shop.test');
        $domain->setSalesChannelId(self::SALES_CHANNEL_ID);
        $domain->setLanguageId('language-id');
        $domain->setCurrencyId('currency-id');

        /** @var EntityRepository<SalesChannelDomainCollection>&MockObject $repository */
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            'sales_channel_domain',
            1,
            new SalesChannelDomainCollection([$domain]),
            null,
            new Criteria(),
            Context::createDefaultContext(),
        ));

        return $repository;
    }
}
