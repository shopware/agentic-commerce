<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Swag\AgenticCommerce\Ucp\Http\ShopwareRequestUriExtractor;
use Symfony\Component\HttpFoundation\Request;
use Ucp\Sdk\Symfony\Bridge\RequestUriExtractorInterface;

/**
 * @internal
 */
#[CoversClass(ShopwareRequestUriExtractor::class)]
class ShopwareRequestUriExtractorTest extends TestCase
{
    protected function tearDown(): void
    {
        // Without trusted proxies the header set is never read, so 0 restores the default behaviour.
        Request::setTrustedProxies([], 0);
    }

    public function testItRestoresTheDomainPrefixCoreStripped(): void
    {
        $request = Request::create('https://shop.example/ucp/2026-08-25/carts?b=2&a=1', Request::METHOD_POST);
        $request->attributes->set(RequestTransformer::ORIGINAL_REQUEST_URI, '/de/ucp/2026-08-25/carts?b=2&a=1');

        $inner = $this->createMock(RequestUriExtractorInterface::class);
        $inner->expects(static::never())->method('extract');

        static::assertSame(
            'https://shop.example/de/ucp/2026-08-25/carts?b=2&a=1',
            (new ShopwareRequestUriExtractor($inner))->extract($request),
        );
    }

    public function testARequestCoreDidNotTransformIsLeftToTheSdk(): void
    {
        $request = Request::create('https://shop.example/.well-known/ucp');

        $inner = $this->createMock(RequestUriExtractorInterface::class);
        $inner->expects(static::once())->method('extract')->with($request)->willReturn('https://shop.example/.well-known/ucp');

        static::assertSame('https://shop.example/.well-known/ucp', (new ShopwareRequestUriExtractor($inner))->extract($request));
    }

    public function testAnUntrustedForwardedHostIsIgnored(): void
    {
        $request = Request::create('https://shop.example/ucp/2026-08-25/carts', Request::METHOD_POST, server: [
            'REMOTE_ADDR' => '203.0.113.7',
            'HTTP_X_FORWARDED_HOST' => 'attacker.example',
        ]);
        $request->attributes->set(RequestTransformer::ORIGINAL_REQUEST_URI, '/de/ucp/2026-08-25/carts');

        $inner = $this->createMock(RequestUriExtractorInterface::class);

        static::assertSame(
            'https://shop.example/de/ucp/2026-08-25/carts',
            (new ShopwareRequestUriExtractor($inner))->extract($request),
        );
    }

    public function testATrustedProxySuppliesSchemeAndHost(): void
    {
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO);
        $request = Request::create('http://internal:8000/ucp/2026-08-25/carts', Request::METHOD_POST, server: [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_HOST' => 'shop.example',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);
        $request->attributes->set(RequestTransformer::ORIGINAL_REQUEST_URI, '/de/ucp/2026-08-25/carts');

        $inner = $this->createMock(RequestUriExtractorInterface::class);

        static::assertSame(
            'https://shop.example/de/ucp/2026-08-25/carts',
            (new ShopwareRequestUriExtractor($inner))->extract($request),
        );
    }
}
