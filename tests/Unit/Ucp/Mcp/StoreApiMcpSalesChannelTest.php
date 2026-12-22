<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Mcp;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\PlatformRequest;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Mcp\StoreApiMcpSalesChannel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Exception\ResourceNotFoundException;

/** @internal */
#[CoversClass(StoreApiMcpSalesChannel::class)]
final class StoreApiMcpSalesChannelTest extends TestCase
{
    private RequestStack $requestStack;

    private MockObject&UcpConfigRepositoryInterface $configRepository;

    private StoreApiMcpSalesChannel $storeApiMcpSalesChannel;

    protected function setUp(): void
    {
        $this->requestStack = new RequestStack();
        $this->configRepository = $this->createMock(UcpConfigRepositoryInterface::class);
        $this->storeApiMcpSalesChannel = new StoreApiMcpSalesChannel(
            $this->requestStack,
            new UcpConfigService($this->configRepository, $this->createStub(LegacyConfigStoreInterface::class)),
        );
    }

    public function testItTakesTheSalesChannelTheStoreApiAuthenticated(): void
    {
        $this->requestStack->push($this->storeApiMcpRequest('headless-channel'));

        static::assertSame('headless-channel', $this->storeApiMcpSalesChannel->id());
    }

    public function testItLeavesARequestBehindTheUcpProxyToItsHost(): void
    {
        $this->requestStack->push(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST));
        $this->requestStack->push($this->storeApiMcpRequest('storefront-channel'));

        static::assertNull($this->storeApiMcpSalesChannel->id());
    }

    public function testItKnowsNoSalesChannelOnAnotherStoreApiRoute(): void
    {
        $cartRequest = Request::create('https://shop.example/store-api/checkout/cart');
        $cartRequest->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, 'storefront-channel');
        $this->requestStack->push($cartRequest);

        static::assertNull($this->storeApiMcpSalesChannel->id());
    }

    public function testItKnowsNoSalesChannelOutsideARequest(): void
    {
        static::assertNull($this->storeApiMcpSalesChannel->id());
    }

    public function testItAcceptsASalesChannelWithUcpAndMcpSwitchedOn(): void
    {
        $this->requestStack->push($this->storeApiMcpRequest('headless-channel'));
        $this->configRepository->expects(static::once())->method('find')->with('headless-channel')->willReturn(new UcpConfig(active: true, enabledTransports: ['rest', 'mcp']));

        $this->storeApiMcpSalesChannel->assertUcpIsActive();
    }

    public function testItDoesNotJudgeARequestBehindTheUcpProxy(): void
    {
        $this->requestStack->push(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST));
        $this->requestStack->push($this->storeApiMcpRequest('storefront-channel'));
        $this->configRepository->expects(static::never())->method('find');

        $this->storeApiMcpSalesChannel->assertUcpIsActive();
    }

    public function testItRefusesASalesChannelWithUcpSwitchedOff(): void
    {
        $this->requestStack->push($this->storeApiMcpRequest('headless-channel'));
        $this->configRepository->method('find')->willReturn(new UcpConfig(active: false, enabledTransports: ['rest', 'mcp']));

        $this->expectExceptionObject(new ResourceNotFoundException('UCP is not active for the sales channel of this access key.'));

        $this->storeApiMcpSalesChannel->assertUcpIsActive();
    }

    public function testItRefusesASalesChannelWithTheMcpTransportSwitchedOff(): void
    {
        $this->requestStack->push($this->storeApiMcpRequest('headless-channel'));
        $this->configRepository->method('find')->willReturn(new UcpConfig(active: true, enabledTransports: ['rest']));

        $this->expectExceptionObject(new ResourceNotFoundException('The UCP MCP transport is not active for the sales channel of this access key.'));

        $this->storeApiMcpSalesChannel->assertUcpIsActive();
    }

    private function storeApiMcpRequest(string $authenticatedSalesChannelId): Request
    {
        $request = Request::create('https://shop.example/store-api/_mcp?toolsets=ucp', Request::METHOD_POST);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID, $authenticatedSalesChannelId);

        return $request;
    }
}
