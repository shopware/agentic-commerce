<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedResponseListener;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Ucp\Sdk\Error\RestErrorRenderer;

/** @internal */
final class EmbeddedResponseListenerTest extends TestCase
{
    private UcpConfig $config;

    private EmbeddedResponseListener $listener;

    private HttpKernelInterface $kernel;

    protected function setUp(): void
    {
        $this->config = new UcpConfig(active: true, enabledTransports: ['rest', 'embedded'], embeddedAllowedOrigins: []);
        $this->kernel = $this->createMock(HttpKernelInterface::class);

        $repository = $this->createMock(UcpConfigRepositoryInterface::class);
        $repository->method('find')->willReturnCallback(fn (): UcpConfig => $this->config);

        $legacyStore = $this->createMock(LegacyConfigStoreInterface::class);
        $legacyStore->method('get')->willReturnCallback(fn (string $key): mixed => match ($key) {
            'SwagAgenticCommerce.config.active' => $this->config->active,
            'SwagAgenticCommerce.config.enabledTransports' => $this->config->enabledTransports,
            'SwagAgenticCommerce.config.embeddedAllowedOrigins' => $this->config->embeddedAllowedOrigins,
            'SwagAgenticCommerce.config.embeddedFrameAncestors' => $this->config->embeddedFrameAncestors,
            default => null,
        });

        $domainRepository = $this->createMock(EntityRepository::class);
        $domainRepository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'sales_channel_domain',
                0,
                new EntityCollection(),
                null,
                $criteria,
                $context,
            ),
        );

        $this->listener = new EmbeddedResponseListener(
            new UcpConfigService($repository, $legacyStore),
            new SalesChannelDomainResolver($domainRepository),
            new RestErrorRenderer(),
        );
    }

    #[Test]
    public function testItBlocksEmbeddedRequestsWhenAllowedOriginsAreEmpty(): void
    {
        $event = new RequestEvent(
            $this->kernel,
            Request::create('https://shop.example/ucp/embedded/cart/cart-id'),
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener->onKernelRequest($event);

        self::assertTrue($event->hasResponse());
        self::assertSame(Response::HTTP_FORBIDDEN, $event->getResponse()->getStatusCode());
    }

    #[Test]
    public function testItBlocksEmbeddedRequestsWhenFrameAncestorsAreEmptyBecauseNoHostCouldFrameThePage(): void
    {
        $this->config = new UcpConfig(active: true, enabledTransports: ['rest', 'embedded'], embeddedAllowedOrigins: ['https://assistant.example']);
        $event = new RequestEvent(
            $this->kernel,
            Request::create('https://shop.example/ucp/embedded/checkout/checkout-id', server: ['HTTP_ORIGIN' => 'https://assistant.example']),
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener->onKernelRequest($event);

        self::assertTrue($event->hasResponse());
        self::assertSame(Response::HTTP_FORBIDDEN, $event->getResponse()->getStatusCode());
    }

    #[Test]
    public function testItAllowsConfiguredEmbeddedOrigin(): void
    {
        $this->config = new UcpConfig(active: true, enabledTransports: ['rest', 'embedded'], embeddedAllowedOrigins: ['https://assistant.example'], embeddedFrameAncestors: ['https://assistant.example']);

        $event = new RequestEvent(
            $this->kernel,
            Request::create('https://shop.example/ucp/embedded/cart/cart-id', server: ['HTTP_ORIGIN' => 'https://assistant.example']),
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener->onKernelRequest($event);

        self::assertFalse($event->hasResponse());
        self::assertSame(['https://assistant.example'], $event->getRequest()->attributes->get('ucp_embedded_allowed_origins'));
    }

    #[Test]
    public function testItAppliesThePathPrefixedChannelsFrameAncestorsAfterCoreStrippedThePrefix(): void
    {
        $ucpConfigRepository = $this->createMock(UcpConfigRepositoryInterface::class);
        $ucpConfigRepository->method('find')->willReturnCallback(static fn (string $salesChannelId): ?UcpConfig => 'sales-channel-de' === $salesChannelId
            ? new UcpConfig(active: true, enabledTransports: ['rest', 'embedded'], embeddedAllowedOrigins: ['https://assistant.example'], embeddedFrameAncestors: ['https://assistant.example'])
            : null);
        $pathPrefixedDomain = new SalesChannelDomainEntity();
        $pathPrefixedDomain->setId('domain-de');
        $pathPrefixedDomain->setSalesChannelId('sales-channel-de');
        $pathPrefixedDomain->setLanguageId('language-id');
        $pathPrefixedDomain->setCurrencyId('currency-id');
        $pathPrefixedDomain->setUrl('https://shop.example/de');
        /** @var StaticEntityRepository<SalesChannelDomainCollection> $domainRepository */
        $domainRepository = new StaticEntityRepository([new SalesChannelDomainCollection([$pathPrefixedDomain])]);
        $listener = new EmbeddedResponseListener(
            new UcpConfigService($ucpConfigRepository, $this->createStub(LegacyConfigStoreInterface::class)),
            new SalesChannelDomainResolver($domainRepository),
            new RestErrorRenderer(),
        );
        $embeddedCartRequest = Request::create('https://shop.example/ucp/embedded/cart/cart-id');
        $embeddedCartRequest->attributes->set(RequestTransformer::ORIGINAL_REQUEST_URI, '/de/ucp/embedded/cart/cart-id');
        $event = new ResponseEvent($this->kernel, $embeddedCartRequest, HttpKernelInterface::MAIN_REQUEST, new Response());

        $listener->onKernelResponse($event);

        self::assertSame('frame-ancestors https://assistant.example', $event->getResponse()->headers->get('Content-Security-Policy'));
    }

    /**
     * Load-bearing invariant, not an oversight: browsers omit the `Origin` header on
     * iframe and top-level GET navigations, which is how the embedded surface is
     * actually loaded. Turning an absent `Origin` into a 403 would break every real
     * browser load of this feature. Cross-origin framing is enforced by the
     * frame-ancestors CSP, cross-origin reads by Access-Control-Allow-Origin, and the
     * payload by possession of the cart/checkout token in the URL.
     */
    #[Test]
    public function testItAllowsOriginLessRequestsBecauseBrowsersOmitOriginOnNavigations(): void
    {
        $this->config = new UcpConfig(active: true, enabledTransports: ['rest', 'embedded'], embeddedAllowedOrigins: ['https://assistant.example'], embeddedFrameAncestors: ['https://assistant.example']);

        $event = new RequestEvent(
            $this->kernel,
            Request::create('https://shop.example/ucp/embedded/cart/cart-id'),
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener->onKernelRequest($event);

        self::assertFalse($event->hasResponse());
        self::assertSame(['https://assistant.example'], $event->getRequest()->attributes->get('ucp_embedded_allowed_origins'));
    }

    #[Test]
    public function testItHandlesEmbeddedPreflightRequestsBeforeShopwareCorsFallbacks(): void
    {
        $this->config = new UcpConfig(
            active: true,
            enabledTransports: ['rest', 'embedded'],
            embeddedAllowedOrigins: ['https://assistant.example'],
            embeddedFrameAncestors: ['https://assistant.example'],
        );

        $event = new RequestEvent(
            $this->kernel,
            Request::create(
                'https://shop.example/ucp/embedded/cart/cart-id',
                Request::METHOD_OPTIONS,
                server: ['HTTP_ORIGIN' => 'https://assistant.example'],
            ),
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener->onKernelRequest($event);

        self::assertTrue($event->hasResponse());
        self::assertSame(Response::HTTP_NO_CONTENT, $event->getResponse()->getStatusCode());
        self::assertSame('https://assistant.example', $event->getResponse()->headers->get('Access-Control-Allow-Origin'));
        self::assertSame('GET, OPTIONS', $event->getResponse()->headers->get('Access-Control-Allow-Methods'));
        self::assertSame('Content-Type, Accept', $event->getResponse()->headers->get('Access-Control-Allow-Headers'));
        self::assertSame('frame-ancestors https://assistant.example', $event->getResponse()->headers->get('Content-Security-Policy'));
    }

    #[Test]
    public function testItAnswersOriginLessPreflightsWithoutACorsGrant(): void
    {
        $this->config = new UcpConfig(
            active: true,
            enabledTransports: ['rest', 'embedded'],
            embeddedAllowedOrigins: ['https://assistant.example'],
            embeddedFrameAncestors: ['https://assistant.example'],
        );

        $event = new RequestEvent(
            $this->kernel,
            Request::create('https://shop.example/ucp/embedded/cart/cart-id', Request::METHOD_OPTIONS),
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener->onKernelRequest($event);

        self::assertTrue($event->hasResponse());
        self::assertSame(Response::HTTP_NO_CONTENT, $event->getResponse()->getStatusCode());
        self::assertFalse($event->getResponse()->headers->has('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function testItSetsTokenHygieneHeadersOnEmbeddedResponses(): void
    {
        $this->config = new UcpConfig(
            active: true,
            enabledTransports: ['rest', 'embedded'],
            embeddedAllowedOrigins: ['https://assistant.example'],
            embeddedFrameAncestors: ['https://assistant.example'],
        );

        $request = Request::create(
            'https://shop.example/ucp/embedded/checkout/checkout-id',
            server: ['HTTP_ORIGIN' => 'https://assistant.example'],
        );
        $response = new Response('<html></html>');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

        $this->listener->onKernelResponse(new ResponseEvent(
            $this->kernel,
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        self::assertSame('Origin', $response->headers->get('Vary'));
        self::assertSame('frame-ancestors https://assistant.example', $response->headers->get('Content-Security-Policy'));
        self::assertFalse($response->headers->has('X-Frame-Options'));
        self::assertSame('https://assistant.example', $response->headers->get('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function testItSetsTokenHygieneHeadersOnOriginLessEmbeddedResponses(): void
    {
        $this->config = new UcpConfig(active: true, enabledTransports: ['rest', 'embedded'], embeddedAllowedOrigins: ['https://assistant.example'], embeddedFrameAncestors: ['https://assistant.example']);

        $response = new Response('<html></html>');

        $this->listener->onKernelResponse(new ResponseEvent(
            $this->kernel,
            Request::create('https://shop.example/ucp/embedded/checkout/checkout-id'),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    /**
     * @param list<string>          $embeddedAllowedOrigins
     * @param array<string, string> $server
     */
    #[Test]
    #[DataProvider('requestsToADisabledEmbeddedTransport')]
    public function testItRefusesEveryRequestToADisabledEmbeddedTransportLikeTheSdkRefusesItsGet(string $method, array $embeddedAllowedOrigins, array $server): void
    {
        $this->config = new UcpConfig(active: true, enabledTransports: ['rest'], embeddedAllowedOrigins: $embeddedAllowedOrigins);
        $event = new RequestEvent(
            $this->kernel,
            Request::create('https://shop.example/ucp/embedded/checkout/checkout-id', $method, server: $server),
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener->onKernelRequest($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        self::assertSame(['code' => 'endpoint_not_found', 'content' => 'This endpoint is not available.'], json_decode((string) $response->getContent(), true));
        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    /**
     * @return iterable<string, array{string, list<string>, array<string, string>}>
     */
    public static function requestsToADisabledEmbeddedTransport(): iterable
    {
        $allowlisted = ['https://assistant.example'];

        yield 'preflight from an allowed origin' => [Request::METHOD_OPTIONS, $allowlisted, ['HTTP_ORIGIN' => 'https://assistant.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']];
        yield 'GET from an allowed origin' => [Request::METHOD_GET, $allowlisted, ['HTTP_ORIGIN' => 'https://assistant.example']];
        yield 'origin-less preflight' => [Request::METHOD_OPTIONS, $allowlisted, []];
        yield 'preflight from a foreign origin' => [Request::METHOD_OPTIONS, $allowlisted, ['HTTP_ORIGIN' => 'https://foreign.example']];
        yield 'preflight without configured origins' => [Request::METHOD_OPTIONS, [], ['HTTP_ORIGIN' => 'https://assistant.example']];
    }

    #[Test]
    public function testItWithholdsTheConfiguredFrameAncestorsAndOriginGrantFromADisabledEmbeddedTransport(): void
    {
        $this->config = new UcpConfig(
            active: true,
            enabledTransports: ['rest'],
            embeddedAllowedOrigins: ['https://assistant.example'],
            embeddedFrameAncestors: ['https://assistant.example'],
        );
        $response = new Response('', Response::HTTP_NOT_FOUND);

        $this->listener->onKernelResponse(new ResponseEvent(
            $this->kernel,
            Request::create('https://shop.example/ucp/embedded/checkout/checkout-id', server: ['HTTP_ORIGIN' => 'https://assistant.example']),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        self::assertSame("frame-ancestors 'self'", $response->headers->get('Content-Security-Policy'));
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
    }

    #[Test]
    #[DataProvider('embeddedPaths')]
    public function testItSetsTheEmbeddedHeadersOnEveryRouteShapeTheSdkMounts(string $path): void
    {
        $response = new Response();

        $this->listener->onKernelResponse(new ResponseEvent(
            $this->kernel,
            Request::create('https://shop.example'.$path),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
    }

    #[Test]
    #[DataProvider('embeddedPaths')]
    public function testItRefusesAForeignOriginOnEveryRouteShapeTheSdkMounts(string $path): void
    {
        $this->config = new UcpConfig(active: true, enabledTransports: ['rest', 'embedded'], embeddedAllowedOrigins: ['https://assistant.example'], embeddedFrameAncestors: ['https://assistant.example']);
        $event = new RequestEvent(
            $this->kernel,
            Request::create('https://shop.example'.$path, server: ['HTTP_ORIGIN' => 'https://foreign.example']),
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener->onKernelRequest($event);

        self::assertTrue($event->hasResponse());
        self::assertSame(Response::HTTP_FORBIDDEN, $event->getResponse()->getStatusCode());
    }

    #[Test]
    #[DataProvider('embeddedPaths')]
    public function testItAnswersAPreflightOnEveryRouteShapeTheSdkMounts(string $path): void
    {
        $this->config = new UcpConfig(active: true, enabledTransports: ['rest', 'embedded'], embeddedAllowedOrigins: ['https://assistant.example'], embeddedFrameAncestors: ['https://assistant.example']);
        $event = new RequestEvent(
            $this->kernel,
            Request::create('https://shop.example'.$path, Request::METHOD_OPTIONS, server: ['HTTP_ORIGIN' => 'https://assistant.example']),
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener->onKernelRequest($event);

        self::assertTrue($event->hasResponse());
        self::assertSame(Response::HTTP_NO_CONTENT, $event->getResponse()->getStatusCode());
    }

    #[Test]
    #[DataProvider('pathsThatAreNotEmbeddedRoutes')]
    public function testItLeavesEveryOtherPathAlone(string $path): void
    {
        $this->config = new UcpConfig(active: true, enabledTransports: ['rest', 'embedded'], embeddedAllowedOrigins: ['https://assistant.example'], embeddedFrameAncestors: ['https://assistant.example']);
        $request = Request::create('https://shop.example'.$path, server: ['HTTP_ORIGIN' => 'https://foreign.example']);
        $requestEvent = new RequestEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $response = new Response();

        $this->listener->onKernelRequest($requestEvent);
        $this->listener->onKernelResponse(new ResponseEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertFalse($requestEvent->hasResponse());
        self::assertFalse($response->headers->has('Content-Security-Policy'));
        self::assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function embeddedPaths(): iterable
    {
        yield 'unversioned cart' => ['/ucp/embedded/cart/cart-id'];
        yield 'unversioned checkout' => ['/ucp/embedded/checkout/checkout-id'];
        yield 'unversioned payment action' => ['/ucp/embedded/payment-action/action-id'];
        yield 'versioned cart' => ['/ucp/2026-08-25/embedded/cart/cart-id'];
        yield 'versioned checkout of the older version' => ['/ucp/2026-04-08/embedded/checkout/checkout-id'];
        yield 'versioned payment action' => ['/ucp/2026-08-25/embedded/payment-action/action-id'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsThatAreNotEmbeddedRoutes(): iterable
    {
        yield 'a longer first segment' => ['/ucp/embeddedx/cart/cart-id'];
        yield 'the store-api prefix' => ['/store-api/ucp/embedded/cart/cart-id'];
        yield 'the store-api prefix on a versioned path' => ['/store-api/ucp/2026-08-25/embedded/cart/cart-id'];
        yield 'a sales channel path prefix that was not stripped' => ['/de/ucp/embedded/cart/cart-id'];
        yield 'a version that is not a date' => ['/ucp/v1/embedded/cart/cart-id'];
        yield 'a version with the wrong shape' => ['/ucp/2026-8-25/embedded/cart/cart-id'];
        yield 'a type the route does not accept' => ['/ucp/2026-08-25/embedded/order/order-id'];
        yield 'an unversioned type the route does not accept' => ['/ucp/embedded/order/order-id'];
        yield 'a missing id' => ['/ucp/2026-08-25/embedded/cart/'];
        yield 'an id with a further segment' => ['/ucp/embedded/cart/cart-id/extra'];
        yield 'the versioned REST route' => ['/ucp/2026-08-25/v1/carts'];
        yield 'the discovery document' => ['/.well-known/ucp'];
    }
}
