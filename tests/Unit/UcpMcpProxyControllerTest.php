<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Mcp\Api\UcpMcpProxyController;
use Swag\AgenticCommerce\Ucp\Mcp\UcpMcpToolset;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Config\SecurityConfig;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Domain\Http\TransportResponse;
use Ucp\Sdk\Enum\UcpProtocolVersion;
use Ucp\Sdk\Error\JsonRpcErrorRenderer;
use Ucp\Sdk\Error\ProtocolErrorCode;
use Ucp\Sdk\Error\RestErrorRenderer;
use Ucp\Sdk\Error\UcpProtocolException;
use Ucp\Sdk\Kernel\Operation\OperationRegistry;
use Ucp\Sdk\Kernel\Pipeline\JsonRpcEnvelopeStage;
use Ucp\Sdk\Kernel\Pipeline\PipelineStageInterface;
use Ucp\Sdk\Kernel\Pipeline\StageOrder;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Kernel\ResponseEnvelopeAssembler;
use Ucp\Sdk\Kernel\UcpKernel;
use Ucp\Sdk\Module\CatalogModule;
use Ucp\Sdk\Provider\CatalogProviderInterface;
use Ucp\Sdk\Service\DiagnosticLoggerInterface;
use Ucp\Sdk\Service\PublicRequestUriResolverInterface;
use Ucp\Sdk\Service\RuntimeConfigResolverInterface;
use Ucp\Sdk\Symfony\Bridge\SymfonyHttpBridge;

/** @internal */
final class UcpMcpProxyControllerTest extends TestCase
{
    /** What the SDK kernel's signature stage refuses the message with; null lets it pass. */
    private ?\Throwable $signatureRefusal = null;

    /** @var list<string> the bodies the SDK kernel authenticated */
    private array $authenticated = [];

    /** @var list<UcpProtocolVersion|null> the route version of each message the SDK kernel authenticated */
    private array $authenticatedRouteVersions = [];

    protected function setUp(): void
    {
        $this->signatureRefusal = null;
        $this->authenticated = [];
        $this->authenticatedRouteVersions = [];
    }

    public static function setUpBeforeClass(): void
    {
        if (!class_exists('Shopware\\Core\\Framework\\Mcp\\Controller\\StoreApiMcpServerController')) {
            eval('namespace Shopware\\Core\\Framework\\Mcp\\Controller { final class StoreApiMcpServerController {} }');
        }
    }

    #[Test]
    public function testItReturnsStructuredErrorWhenHostIsUnknown(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::never())->method('handle');

        $controller = $this->controller(
            new SalesChannelDomainCollection(),
            new SalesChannelCollection(),
            new UcpConfig(active: true, enabledTransports: ['mcp']),
            $kernel,
        );

        $response = $controller->proxy(Request::create('https://unknown.example/ucp/mcp'));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));

        $payload = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('error', $payload['ucp']['status']);
        self::assertSame('UCP MCP is not available for this host.', $payload['messages'][0]['content']);
    }

    #[Test]
    public function testItRejectsWhenUcpIsInactive(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::never())->method('handle');

        $controller = $this->controller(
            $this->knownDomains(),
            $this->knownSalesChannels(),
            new UcpConfig(active: false, enabledTransports: ['mcp']),
            $kernel,
        );

        $response = $controller->proxy(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    #[Test]
    public function testItRejectsWhenMcpTransportIsDisabled(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::never())->method('handle');

        $controller = $this->controller(
            $this->knownDomains(),
            $this->knownSalesChannels(),
            new UcpConfig(active: true, enabledTransports: ['rest']),
            $kernel,
        );

        $response = $controller->proxy(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    #[Test]
    public function testItRejectsWhenStoreApiMcpIsUnavailable(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::never())->method('handle');

        $controller = $this->controller(
            $this->knownDomains(),
            $this->knownSalesChannels(),
            new UcpConfig(active: true, enabledTransports: ['mcp']),
            $kernel,
            new ShopwareVersionDetector(versionOverride: '6.6.0.0'),
        );

        $response = $controller->proxy(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    #[Test]
    public function testItRejectsOversizedBodiesBeforeDispatching(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::never())->method('handle');

        $controller = $this->controller(
            $this->knownDomains(),
            $this->knownSalesChannels(),
            new UcpConfig(active: true, enabledTransports: ['mcp']),
            $kernel,
            sdkConfiguration: $this->sdkConfiguration(maxRequestBodyBytes: 4),
        );

        $response = $controller->proxy(Request::create(
            'https://shop.example/ucp/mcp',
            Request::METHOD_POST,
            content: '12345',
        ));

        self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $response->getStatusCode());
    }

    #[Test]
    public function testItProxiesWithoutForwardingBrowserCookies(): void
    {
        $accessKey = 'store-api-access-key';

        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::once())
            ->method('handle')
            ->with(
                self::callback(static function (Request $request) use ($accessKey): bool {
                    self::assertSame('/store-api/_mcp', $request->getPathInfo());
                    self::assertSame('foo=bar', $request->getQueryString());
                    self::assertSame([], $request->cookies->all());
                    self::assertNull($request->headers->get('cookie'));
                    self::assertSame($accessKey, $request->headers->get(PlatformRequest::HEADER_ACCESS_KEY));
                    self::assertSame('keep-me', $request->headers->get('idempotency-key'));
                    self::assertSame('{"jsonrpc":"2.0","method":"tools/list","id":1}', $request->getContent());
                    self::assertNull($request->headers->get('sw-secret-access-key'));

                    return true;
                }),
                HttpKernelInterface::SUB_REQUEST,
            )
            ->willReturn(new Response('proxied'));

        $controller = $this->controller(
            $this->knownDomains(),
            $this->knownSalesChannels($accessKey),
            new UcpConfig(active: true, enabledTransports: ['mcp']),
            $kernel,
        );

        $request = Request::create(
            'https://shop.example/ucp/mcp?foo=bar',
            Request::METHOD_POST,
            server: [
                'HTTP_COOKIE' => 'sw-cache-hash=abc; session=secret',
                'HTTP_SW_SECRET_ACCESS_KEY' => 'client-provided-secret',
                'HTTP_IDEMPOTENCY_KEY' => 'keep-me',
            ],
            content: '{"jsonrpc":"2.0","method":"tools/list","id":1}',
        );

        $response = $controller->proxy($request);

        self::assertSame('proxied', $response->getContent());
    }

    #[Test]
    public function testItPinsTheUcpToolsetOnTheMainRequest(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::once())
            ->method('handle')
            ->with(self::callback(static function (Request $request): bool {
                // The sub-request keeps the client's query string; core reads the pin from the main request.
                self::assertSame('toolsets=order', $request->getQueryString());

                return true;
            }), HttpKernelInterface::SUB_REQUEST)
            ->willReturn(new Response('proxied'));

        $controller = $this->controller(
            $this->knownDomains(),
            $this->knownSalesChannels('store-api-access-key'),
            new UcpConfig(active: true, enabledTransports: ['mcp']),
            $kernel,
        );

        $request = Request::create('https://shop.example/ucp/mcp?toolsets=order', Request::METHOD_POST, content: '{"jsonrpc":"2.0","method":"tools/list","id":1}');

        $controller->proxy($request);

        self::assertSame('order,'.UcpMcpToolset::NAME, $request->query->get(UcpMcpToolset::QUERY_PARAMETER));
        self::assertSame('https://shop.example/ucp/mcp?toolsets=order', $request->getUri(), 'The signed URI must stay as the client sent it.');
    }

    #[Test]
    public function testItDoesNotPinTheUcpToolsetTwice(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturn(new Response('proxied'));

        $controller = $this->controller(
            $this->knownDomains(),
            $this->knownSalesChannels('store-api-access-key'),
            new UcpConfig(active: true, enabledTransports: ['mcp']),
            $kernel,
        );

        $request = Request::create('https://shop.example/ucp/mcp?toolsets=ucp,%20,order', Request::METHOD_POST, content: '{"jsonrpc":"2.0","method":"tools/list","id":1}');

        $controller->proxy($request);

        self::assertSame('ucp,order', $request->query->get(UcpMcpToolset::QUERY_PARAMETER));
    }

    #[Test]
    public function testItDoesNotBypassGatingForOptionsRequests(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::never())->method('handle');

        $controller = $this->controller(
            $this->knownDomains(),
            $this->knownSalesChannels(),
            new UcpConfig(active: false, enabledTransports: ['mcp']),
            $kernel,
        );

        $response = $controller->proxy(Request::create('https://shop.example/ucp/mcp', Request::METHOD_OPTIONS));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    #[Test]
    public function testItForwardsOptionsRequestsWhenMcpIsAvailable(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::once())
            ->method('handle')
            ->with(self::isInstanceOf(Request::class), HttpKernelInterface::SUB_REQUEST)
            ->willReturn(new Response('', Response::HTTP_NO_CONTENT));

        $controller = $this->controller(
            $this->knownDomains(),
            $this->knownSalesChannels(),
            new UcpConfig(active: true, enabledTransports: ['mcp']),
            $kernel,
        );

        $response = $controller->proxy(Request::create('https://shop.example/ucp/mcp', Request::METHOD_OPTIONS));

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
    }

    #[Test]
    public function testItRefusesASessionMethodTheSdkKernelRefusesWithoutForwardingIt(): void
    {
        $this->signatureRefusal = new UcpProtocolException(ProtocolErrorCode::SignatureMissing, 'The request carries no signature.');
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::never())->method('handle');
        $controller = $this->controller($this->knownDomains(), $this->knownSalesChannels(), new UcpConfig(active: true, enabledTransports: ['mcp']), $kernel);

        $response = $controller->proxy(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST, content: '{"jsonrpc":"2.0","id":"init-1","method":"initialize","params":{}}'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('init-1', $payload['id']);
        self::assertSame('signature_missing', $payload['error']['data']['code']);
    }

    #[Test]
    public function testItForwardsASessionMethodOnlyAfterTheSdkKernelAuthenticatedIt(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::once())->method('handle')->willReturn(new Response('proxied'));
        $controller = $this->controller($this->knownDomains(), $this->knownSalesChannels(), new UcpConfig(active: true, enabledTransports: ['mcp']), $kernel);

        $response = $controller->proxy(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST, content: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'));

        self::assertSame('proxied', $response->getContent());
        self::assertSame(['{"jsonrpc":"2.0","id":1,"method":"tools/list"}'], $this->authenticated);
    }

    #[Test]
    public function testItAuthenticatesASessionMethodOnTheUnversionedRouteWithoutARouteVersion(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->method('handle')->willReturn(new Response('proxied'));
        $controller = $this->controller($this->knownDomains(), $this->knownSalesChannels(), new UcpConfig(active: true, enabledTransports: ['mcp']), $kernel);

        $controller->proxy(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST, content: '{"jsonrpc":"2.0","id":"init-1","method":"initialize","params":{}}'));

        self::assertSame([null], $this->authenticatedRouteVersions, '/ucp/mcp serves the primary version.');
    }

    #[Test]
    public function testItAuthenticatesASessionMethodOnAVersionedRouteForThatVersion(): void
    {
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->method('handle')->willReturn(new Response('proxied'));
        $controller = $this->controller($this->knownDomains(), $this->knownSalesChannels(), new UcpConfig(active: true, enabledTransports: ['mcp']), $kernel);
        $request = Request::create('https://shop.example/ucp/2026-04-08/mcp', Request::METHOD_POST, content: '{"jsonrpc":"2.0","id":"init-1","method":"initialize","params":{}}');
        $request->attributes->set(UcpMcpProxyController::VERSION_ATTRIBUTE, '2026-04-08');

        $controller->proxy($request);

        self::assertSame([UcpProtocolVersion::V20260408], $this->authenticatedRouteVersions);
    }

    #[Test]
    public function testItAuthenticatesACallToACoreToolset(): void
    {
        $this->signatureRefusal = new UcpProtocolException(ProtocolErrorCode::SignatureMissing, 'The request carries no signature.');
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::never())->method('handle');
        $controller = $this->controller($this->knownDomains(), $this->knownSalesChannels(), new UcpConfig(active: true, enabledTransports: ['mcp']), $kernel);

        $response = $controller->proxy(Request::create('https://shop.example/ucp/mcp?toolsets=order', Request::METHOD_POST, content: '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"order-search","arguments":{}}}'));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }

    #[Test]
    public function testItLeavesAUcpToolCallToTheKernelTheToolHandsItTo(): void
    {
        $this->signatureRefusal = new UcpProtocolException(ProtocolErrorCode::SignatureMissing, 'The request carries no signature.');
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects(self::once())->method('handle')->willReturn(new Response('proxied'));
        $controller = $this->controller($this->knownDomains(), $this->knownSalesChannels(), new UcpConfig(active: true, enabledTransports: ['mcp']), $kernel);

        $response = $controller->proxy(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST, content: '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"search_catalog","arguments":{}}}'));

        self::assertSame('proxied', $response->getContent());
        self::assertSame([], $this->authenticated, 'Authenticating here as well would consume the signature nonce twice.');
    }

    private function controller(
        SalesChannelDomainCollection $domains,
        SalesChannelCollection $salesChannels,
        UcpConfig $config,
        ?HttpKernelInterface $kernel = null,
        ?ShopwareVersionDetector $versionDetector = null,
        ?RuntimeConfig $sdkConfiguration = null,
    ): UcpMcpProxyController {
        return new UcpMcpProxyController(
            $kernel ?? $this->createMock(HttpKernelInterface::class),
            $this->domainResolver($domains),
            $this->salesChannelRepository($salesChannels),
            $this->configService($config),
            $versionDetector ?? new ShopwareVersionDetector(versionOverride: '6.7.0.0'),
            $sdkConfiguration ?? $this->sdkConfiguration(),
            $this->ucpKernel(),
            new SymfonyHttpBridge(),
            new OperationRegistry([new CatalogModule($this->createMock(CatalogProviderInterface::class))]),
        );
    }

    private function ucpKernel(): UcpKernel
    {
        $signature = $this->createMock(PipelineStageInterface::class);
        $signature->method('order')->willReturn(StageOrder::SIGNATURE);
        $signature->method('process')->willReturnCallback(function (RequestContext $context, \Closure $next): TransportResponse {
            if (null !== $this->signatureRefusal) {
                throw $this->signatureRefusal;
            }
            $this->authenticated[] = $context->request->body;
            $this->authenticatedRouteVersions[] = $context->routeVersion;

            return $next($context);
        });
        $uris = $this->createMock(PublicRequestUriResolverInterface::class);
        $uris->method('resolve')->willReturnCallback(static fn (HttpRequest $request): string => $request->absoluteUri);
        $configs = $this->createMock(RuntimeConfigResolverInterface::class);
        $configs->method('resolve')->willReturn($this->sdkConfiguration());

        return new UcpKernel([new JsonRpcEnvelopeStage(), $signature], $uris, $configs, new ResponseEnvelopeAssembler(), new RestErrorRenderer(), new JsonRpcErrorRenderer(), $this->createMock(DiagnosticLoggerInterface::class));
    }

    private function configService(UcpConfig $config): UcpConfigService
    {
        $repository = new class($config) implements UcpConfigRepositoryInterface {
            public function __construct(private UcpConfig $config)
            {
            }

            public function find(string $salesChannelId): UcpConfig
            {
                return $this->config;
            }

            public function findMany(array $salesChannelIds): array
            {
                return [];
            }

            public function save(string $salesChannelId, UcpConfig $config): void
            {
            }

            public function profileDomains(): array
            {
                return [];
            }

            public function activeSalesChannelIds(): array
            {
                return [];
            }
        };

        $legacyStore = $this->createMock(LegacyConfigStoreInterface::class);

        return new UcpConfigService($repository, $legacyStore);
    }

    private function sdkConfiguration(int $maxRequestBodyBytes = 1048576): RuntimeConfig
    {
        return RuntimeConfig::builder('https://shop.example')
            ->withSecurity(new SecurityConfig(maxRequestBodyBytes: $maxRequestBodyBytes))
            ->build();
    }

    private function domainResolver(SalesChannelDomainCollection $domains): SalesChannelDomainResolver
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'sales_channel_domain',
                $domains->count(),
                $domains,
                null,
                $criteria,
                $context,
            ),
        );

        return new SalesChannelDomainResolver($repository);
    }

    /**
     * @return EntityRepository<SalesChannelCollection>
     */
    private function salesChannelRepository(SalesChannelCollection $salesChannels): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'sales_channel',
                $salesChannels->count(),
                $salesChannels,
                null,
                $criteria,
                $context,
            ),
        );

        return $repository;
    }

    private function knownDomains(): SalesChannelDomainCollection
    {
        return new SalesChannelDomainCollection([
            $this->salesChannelDomain('22222222222222222222222222222222'),
        ]);
    }

    private function knownSalesChannels(string $accessKey = 'store-api-access-key'): SalesChannelCollection
    {
        return new SalesChannelCollection([
            $this->salesChannel('22222222222222222222222222222222', $accessKey),
        ]);
    }

    private function salesChannelDomain(string $salesChannelId): SalesChannelDomainEntity
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setId('11111111111111111111111111111111');
        $domain->setSalesChannelId($salesChannelId);
        $domain->setLanguageId('33333333333333333333333333333333');
        $domain->setCurrencyId('44444444444444444444444444444444');
        $domain->setUrl('https://shop.example');

        return $domain;
    }

    private function salesChannel(string $salesChannelId, string $accessKey): SalesChannelEntity
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);
        $salesChannel->setAccessKey($accessKey);

        return $salesChannel;
    }
}
