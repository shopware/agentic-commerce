<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Http\SymfonyRequestContextFactory;
use Swag\AgenticCommerce\Ucp\Mcp\StoreApiMcpSalesChannel;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCartCancelTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCartGetTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCatalogLookupTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCatalogSearchTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutCancelTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutGetTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpDiscountApplyTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpMcpToolContext;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpOrderGetTool;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Exception\ValidationException;
use Ucp\Sdk\Model\Config\RuntimeConfiguration;
use Ucp\Sdk\Model\RequestContext;
use Ucp\Sdk\Service\CapabilityRegistryInterface;
use Ucp\Sdk\Service\HttpRequestContextFactoryInterface;
use Ucp\Sdk\Service\IdempotencyServiceInterface;
use Ucp\Sdk\Service\ProtocolValidatorInterface;
use Ucp\Sdk\Symfony\Bridge\HttpPayloadMapper;
use Ucp\Sdk\Symfony\Operation\ShoppingOperationExecutor;

/**
 * Drives each tool through the real SDK executor up to protocol validation, which refuses the
 * request, so the test pins the operation a tool asks for and how a refusal reaches the agent.
 *
 * @internal
 */
#[CoversClass(UcpCartCancelTool::class)]
#[CoversClass(UcpCartGetTool::class)]
#[CoversClass(UcpCatalogLookupTool::class)]
#[CoversClass(UcpCatalogSearchTool::class)]
#[CoversClass(UcpCheckoutCancelTool::class)]
#[CoversClass(UcpCheckoutGetTool::class)]
#[CoversClass(UcpDiscountApplyTool::class)]
#[CoversClass(UcpOrderGetTool::class)]
final class UcpMcpToolOperationTest extends TestCase
{
    private ProtocolValidatorInterface&MockObject $protocolValidator;

    private ShoppingOperationExecutor $executor;

    private UcpMcpToolContext $toolContext;

    protected function setUp(): void
    {
        $this->protocolValidator = $this->createMock(ProtocolValidatorInterface::class);
        $this->executor = new ShoppingOperationExecutor(
            $this->createMock(CapabilityRegistryInterface::class),
            $this->protocolValidator,
            new HttpPayloadMapper(),
            [],
            [],
            [],
            new EventDispatcher(),
        );

        $request = Request::create('https://shop.example/ucp/mcp');
        $request->attributes->set(SymfonyRequestContextFactory::REQUEST_CONTEXT_ATTRIBUTE, new RequestContext(
            'shop.example',
            runtimeConfiguration: new RuntimeConfiguration('2026-08-25', 'https://shop.example', idempotencyRequired: false),
        ));
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $this->toolContext = new UcpMcpToolContext(
            new SymfonyRequestContextFactory($this->createMock(HttpRequestContextFactoryInterface::class)),
            $this->createMock(IdempotencyServiceInterface::class),
            $requestStack,
            $this->createMock(Connection::class),
            new NullLogger(),
            new StoreApiMcpSalesChannel($requestStack, new UcpConfigService(
                $this->createStub(UcpConfigRepositoryInterface::class),
                $this->createStub(LegacyConfigStoreInterface::class),
            )),
            true,
        );
    }

    /**
     * @param \Closure(ShoppingOperationExecutor, UcpMcpToolContext): (McpToolResult|string) $call
     * @param array<string, mixed>                                                           $payload
     */
    #[DataProvider('toolCalls')]
    public function testToolRendersARefusedOperationAsAToolError(\Closure $call, string $operation, array $payload): void
    {
        $this->protocolValidator->expects(self::once())
            ->method('validateRequest')
            ->with($operation, $payload)
            ->willThrowException(new ValidationException('Request does not match the schema.', ['$.id is invalid']));

        $result = $call($this->executor, $this->toolContext);

        self::assertInstanceOf(McpToolResult::class, $result);
        $error = $result->error;
        self::assertNotNull($error);
        self::assertSame('Request does not match the schema.', $error->message);
        self::assertSame(['$.id is invalid'], $error->details['violations'] ?? null);
    }

    /**
     * @return iterable<string, array{\Closure(ShoppingOperationExecutor, UcpMcpToolContext): (McpToolResult|string), string, array<string, mixed>}>
     */
    public static function toolCalls(): iterable
    {
        yield 'search_catalog sends the query and limit' => [
            static fn (ShoppingOperationExecutor $executor, UcpMcpToolContext $context) => (new UcpCatalogSearchTool($executor, $context))('shoes', 5),
            'catalog.search',
            ['query' => 'shoes', 'limit' => 5],
        ];
        yield 'lookup_catalog decodes the id list' => [
            static fn (ShoppingOperationExecutor $executor, UcpMcpToolContext $context) => (new UcpCatalogLookupTool($executor, $context))('["p-1","p-2"]'),
            'catalog.lookup',
            ['ids' => ['p-1', 'p-2']],
        ];
        yield 'get_cart sends the cart id' => [
            static fn (ShoppingOperationExecutor $executor, UcpMcpToolContext $context) => (new UcpCartGetTool($executor, $context))('cart-1'),
            'cart.get',
            ['id' => 'cart-1'],
        ];
        yield 'cancel_cart sends the cart id' => [
            static fn (ShoppingOperationExecutor $executor, UcpMcpToolContext $context) => (new UcpCartCancelTool($executor, $context))('cart-1', false),
            'cart.cancel',
            ['id' => 'cart-1'],
        ];
        yield 'apply_discount sends the cart id and code' => [
            static fn (ShoppingOperationExecutor $executor, UcpMcpToolContext $context) => (new UcpDiscountApplyTool($executor, $context))('cart-1', 'SAVE10', false),
            'discount.apply',
            ['cart_id' => 'cart-1', 'code' => 'SAVE10'],
        ];
        yield 'get_checkout sends the checkout id' => [
            static fn (ShoppingOperationExecutor $executor, UcpMcpToolContext $context) => (new UcpCheckoutGetTool($executor, $context))('checkout-1'),
            'checkout.get',
            ['id' => 'checkout-1'],
        ];
        yield 'cancel_checkout sends the checkout id' => [
            static fn (ShoppingOperationExecutor $executor, UcpMcpToolContext $context) => (new UcpCheckoutCancelTool($executor, $context))('checkout-1', false),
            'checkout.cancel',
            ['id' => 'checkout-1'],
        ];
        yield 'get_order sends the order id' => [
            static fn (ShoppingOperationExecutor $executor, UcpMcpToolContext $context) => (new UcpOrderGetTool($executor, $context))('order-1'),
            'order.get',
            ['id' => 'order-1'],
        ];
    }
}
