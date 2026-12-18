<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Config;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigResolver;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Config\SecurityConfig;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Enum\PlatformPolicy;
use Ucp\Sdk\Enum\SignaturePolicy;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Enum\UcpProtocolVersion;
use Ucp\Sdk\Error\ProtocolErrorCode;
use Ucp\Sdk\Error\UcpProtocolException;

/** @internal */
#[CoversClass(ShopwareRuntimeConfigResolver::class)]
final class ShopwareRuntimeConfigResolverTest extends TestCase
{
    private UcpConfig $channelConfig;

    private string $shopwareVersion = '6.7.0.0';

    private ?string $accessKeySalesChannelId = null;

    protected function setUp(): void
    {
        $this->channelConfig = UcpConfig::fromArray(['active' => true]);
    }

    public function testItServesThePathPrefixedChannelTheRequestAddresses(): void
    {
        $config = $this->resolve('https://shop.example/de/ucp/v1/carts');

        self::assertSame('sales-channel-de', $config->tenantId);
        self::assertSame('https://shop.example/de', $config->protocol->baseUri);
    }

    public function testItServesBothProtocolVersionsWithTheNewestAsPrimary(): void
    {
        $protocol = $this->resolve('https://shop.example/ucp/v1/carts')->protocol;

        self::assertSame(UcpProtocolVersion::V20260825, $protocol->primaryVersion);
        self::assertSame([UcpProtocolVersion::V20260825, UcpProtocolVersion::V20260408], $protocol->enabledVersions);
    }

    public function testItServesOnlyTheCapabilitiesTheChannelEnables(): void
    {
        $this->channelConfig = UcpConfig::fromArray(['active' => true, 'enabledCapabilities' => ['catalog', 'order']]);

        self::assertSame(
            ['dev.ucp.shopping.catalog.search', 'dev.ucp.shopping.catalog.lookup', 'dev.ucp.shopping.order'],
            $this->resolve('https://shop.example/ucp/v1/carts')->protocol->enabledCapabilities,
        );
    }

    public function testItTakesTheSecurityPoliciesFromTheChannelAndTheLimitsFromTheBundle(): void
    {
        $this->channelConfig = UcpConfig::fromArray([
            'active' => true,
            'signaturePolicy' => 'log',
            'platformPolicy' => 'listed',
            'remoteProfileAllowlist' => ['platform.example'],
            'agentAllowlist' => ['agent.example'],
        ]);

        $security = $this->resolve('https://shop.example/ucp/v1/carts')->security;

        self::assertSame(SignaturePolicy::Log, $security->signaturePolicy);
        self::assertSame(PlatformPolicy::Listed, $security->platformPolicy);
        self::assertSame(['platform.example'], $security->allowedProfileHosts);
        self::assertSame(['agent.example'], $security->allowedAgentDomains);
        self::assertSame(120, $security->signatureMaxLifetimeSeconds);
        self::assertTrue($security->responseSigningEnabled);
    }

    public function testItAdvertisesTheMcpEndpointOnlyWhereStoreApiMcpExists(): void
    {
        $this->channelConfig = UcpConfig::fromArray(['active' => true, 'enabledTransports' => ['rest', 'mcp']]);
        $this->shopwareVersion = '6.6.10.0';

        self::assertSame([Transport::Rest], $this->resolve('https://shop.example/ucp/v1/carts')->transport->enabled);
    }

    public function testItAdvertisesTheVersionedMcpRouteInTheOlderVersionsProfile(): void
    {
        $this->channelConfig = UcpConfig::fromArray(['active' => true, 'enabledTransports' => ['rest', 'mcp']]);
        $this->shopwareVersion = '6.7.12.0';
        if (!(new ShopwareVersionDetector($this->shopwareVersion))->supportsStoreApiMcp()) {
            static::markTestSkipped('The Store API MCP server needs a Shopware core that ships it with MCP_SERVER active.');
        }

        $transport = $this->resolve('https://shop.example/de/ucp/v1/carts')->transport;

        self::assertSame('https://shop.example/de/ucp/mcp', $transport->endpointFor(Transport::Mcp, UcpProtocolVersion::V20260825));
        self::assertSame('https://shop.example/de/ucp/2026-04-08/mcp', $transport->endpointFor(Transport::Mcp, UcpProtocolVersion::V20260408));
    }

    public function testItTakesEmbeddedOriginsAndIdempotencyFromTheChannel(): void
    {
        $this->channelConfig = UcpConfig::fromArray([
            'active' => true,
            'enabledTransports' => ['rest', 'embedded'],
            'embeddedAllowedOrigins' => ['https://assistant.example'],
            'idempotencyRequired' => false,
        ]);

        $config = $this->resolve('https://shop.example/ucp/v1/carts');

        self::assertSame([Transport::Rest, Transport::Embedded], $config->transport->enabled);
        self::assertSame(['https://assistant.example'], $config->transport->allowedEmbeddedOrigins);
        self::assertFalse($config->idempotency->required);
    }

    public function testItTakesTheEmbeddedFrameAncestorsFromTheChannel(): void
    {
        $this->channelConfig = UcpConfig::fromArray([
            'active' => true,
            'enabledTransports' => ['rest', 'embedded'],
            'embeddedFrameAncestors' => ["'self'", 'https://assistant.example'],
        ]);

        $config = $this->resolve('https://shop.example/ucp/v1/carts');

        self::assertSame(["'self'", 'https://assistant.example'], $config->transport->embeddedFrameAncestors);
    }

    public function testItRefusesAHostNoSalesChannelDomainMatches(): void
    {
        $this->expectRefusal();

        $this->resolve('https://unknown.example/ucp/v1/carts');
    }

    public function testItRefusesAnInactiveChannel(): void
    {
        $this->channelConfig = UcpConfig::fromArray(['active' => false]);

        $this->expectRefusal();

        $this->resolve('https://shop.example/ucp/v1/carts');
    }

    public function testItRefusesAChannelWithEveryCapabilityUnticked(): void
    {
        // An empty list would make the SDK serve every capability it has a module for.
        $this->channelConfig = UcpConfig::fromArray(['active' => true, 'enabledCapabilities' => []]);

        $this->expectRefusal();

        $this->resolve('https://shop.example/ucp/v1/carts');
    }

    public function testItRefusesAChannelWhoseOnlyTransportIsUnavailable(): void
    {
        $this->channelConfig = UcpConfig::fromArray(['active' => true, 'enabledTransports' => ['mcp']]);
        $this->shopwareVersion = '6.6.10.0';

        $this->expectRefusal();

        $this->resolve('https://shop.example/ucp/v1/carts');
    }

    private function expectRefusal(): void
    {
        $this->expectExceptionObject(new UcpProtocolException(ProtocolErrorCode::EndpointNotFound));
    }

    public function testItConfiguresAnUnsavedConfigForTheChannelItIsGiven(): void
    {
        $config = $this->resolver()->forChannel(
            UcpConfig::fromArray(['active' => true, 'enabledCapabilities' => ['order'], 'enabledTransports' => ['rest']]),
            'sales-channel-de',
            'https://shop.example/de',
        );

        self::assertNotNull($config);
        self::assertSame('sales-channel-de', $config->tenantId);
        self::assertSame('https://shop.example/de', $config->protocol->baseUri);
        self::assertSame(['dev.ucp.shopping.order'], $config->protocol->enabledCapabilities);
        self::assertSame([Transport::Rest], $config->transport->enabled);
    }

    public function testItHasNoConfigurationForAConfigThatServesNothing(): void
    {
        self::assertNull($this->resolver()->forChannel(UcpConfig::fromArray(['active' => false]), 'sales-channel-de', 'https://shop.example/de'));
    }

    public function testItLeavesIdentityLinkingOutOnAnHttpBaseUriAndLogsWhy(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('RFC 8414'),
            ['salesChannelId' => 'sales-channel-de', 'baseUri' => 'http://shop.example/de'],
        );

        $config = $this->resolver($logger)->forChannel(
            UcpConfig::fromArray(['active' => true, 'enabledCapabilities' => ['order', 'identity_linking'], 'enabledTransports' => ['rest']]),
            'sales-channel-de',
            'http://shop.example/de',
        );

        self::assertNotNull($config);
        self::assertSame(['dev.ucp.shopping.order'], $config->protocol->enabledCapabilities);
    }

    public function testItServesIdentityLinkingOnAnHttpsBaseUri(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('warning');

        $config = $this->resolver($logger)->forChannel(
            UcpConfig::fromArray(['active' => true, 'enabledCapabilities' => ['order', 'identity_linking'], 'enabledTransports' => ['rest']]),
            'sales-channel-de',
            'https://shop.example/de',
        );

        self::assertNotNull($config);
        self::assertSame(['dev.ucp.shopping.order', 'dev.ucp.common.identity_linking'], $config->protocol->enabledCapabilities);
    }

    public function testAnHttpsProfileDomainServesIdentityLinkingOverAnHttpRequestDomain(): void
    {
        $config = $this->resolver()->forChannel(
            UcpConfig::fromArray(['active' => true, 'profileDomain' => 'https://shop.example', 'enabledCapabilities' => ['identity_linking', 'order'], 'enabledTransports' => ['rest']]),
            'sales-channel-de',
            'http://shop.example/de',
        );

        self::assertNotNull($config);
        self::assertContains('dev.ucp.common.identity_linking', $config->protocol->enabledCapabilities);
    }

    public function testOnStoreApiMcpAChannelWithoutADomainIsRefusedWithAMessageThatAsksForAProfileDomain(): void
    {
        $this->accessKeySalesChannelId = 'sales-channel-headless';

        $this->expectExceptionObject(new UcpProtocolException(ProtocolErrorCode::EndpointNotFound));
        $this->expectExceptionMessage('--profile-domain=');

        $this->resolve('https://api.example/store-api/_mcp');
    }

    public function testOnStoreApiMcpAChannelWithoutADomainIsServedUnderItsProfileDomain(): void
    {
        $this->accessKeySalesChannelId = 'sales-channel-headless';
        $this->channelConfig = UcpConfig::fromArray(['active' => true, 'profileDomain' => 'https://frontend.example']);

        $config = $this->resolve('https://api.example/store-api/_mcp');

        self::assertSame('sales-channel-headless', $config->tenantId);
        self::assertSame('https://frontend.example', $config->protocol->baseUri);
    }

    public function testOnStoreApiMcpAnInactiveChannelWithoutADomainIsRefusedWithoutAMessage(): void
    {
        $this->accessKeySalesChannelId = 'sales-channel-headless';
        $this->channelConfig = UcpConfig::fromArray(['active' => false]);

        try {
            $this->resolve('https://api.example/store-api/_mcp');
            self::fail('Expected a refusal.');
        } catch (UcpProtocolException $exception) {
            self::assertSame(ProtocolErrorCode::EndpointNotFound, $exception->errorCode);
            self::assertStringNotContainsString('profile-domain', $exception->getMessage());
        }
    }

    private function resolve(string $absoluteUri): RuntimeConfig
    {
        return $this->resolver()->resolve(new HttpRequest('POST', $absoluteUri, [], [], ''));
    }

    private function resolver(LoggerInterface $logger = new NullLogger()): ShopwareRuntimeConfigResolver
    {
        $configRepository = $this->createMock(UcpConfigRepositoryInterface::class);
        $configRepository->method('find')->willReturn($this->channelConfig);

        $requestStack = new RequestStack();
        if (null !== $this->accessKeySalesChannelId) {
            $request = Request::create('https://api.example/store-api/_mcp', 'POST');
            $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, $this->accessKeySalesChannelId);
            $requestStack->push($request);
        }

        // The host lookup, then the domains of the access key's channel, which has none.
        /** @var StaticEntityRepository<SalesChannelDomainCollection> $domainRepository */
        $domainRepository = new StaticEntityRepository([new SalesChannelDomainCollection([
            $this->domain('domain-root', 'sales-channel-root', 'https://shop.example'),
            $this->domain('domain-de', 'sales-channel-de', 'https://shop.example/de'),
        ]), new SalesChannelDomainCollection()]);

        $configured = RuntimeConfig::builder('https://bundle.example')
            ->withSecurity(new SecurityConfig(responseSigningEnabled: true, signatureMaxLifetimeSeconds: 120))
            ->build();

        return new ShopwareRuntimeConfigResolver(
            $configured,
            new RequestSalesChannelResolver(new SalesChannelDomainResolver($domainRepository), $requestStack),
            new UcpConfigService($configRepository, $this->createMock(LegacyConfigStoreInterface::class)),
            new ShopwareVersionDetector($this->shopwareVersion),
            $logger,
        );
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
