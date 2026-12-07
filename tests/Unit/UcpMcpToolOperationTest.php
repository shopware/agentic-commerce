<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCartCancelTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCartCreateTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCartGetTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCartUpdateTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCatalogGetProductTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCatalogLookupTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCatalogSearchTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutCancelTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutCompleteTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutCreateTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutGetTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutUpdateTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpMcpToolContext;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpOrderGetTool;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Domain\Http\HttpResponse;
use Ucp\Sdk\Domain\Http\TransportResponse;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Error\JsonRpcErrorRenderer;
use Ucp\Sdk\Error\RestErrorRenderer;
use Ucp\Sdk\Kernel\Operation\McpTransportBinding;
use Ucp\Sdk\Kernel\Operation\OperationCall;
use Ucp\Sdk\Kernel\Operation\OperationRegistry;
use Ucp\Sdk\Kernel\Pipeline\PipelineStageInterface;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Kernel\ResponseEnvelopeAssembler;
use Ucp\Sdk\Kernel\UcpKernel;
use Ucp\Sdk\Module\CartModule;
use Ucp\Sdk\Module\CatalogModule;
use Ucp\Sdk\Module\CheckoutModule;
use Ucp\Sdk\Module\OrderModule;
use Ucp\Sdk\Provider\CartProviderInterface;
use Ucp\Sdk\Provider\CatalogProviderInterface;
use Ucp\Sdk\Provider\CheckoutProviderInterface;
use Ucp\Sdk\Provider\OrderProviderInterface;
use Ucp\Sdk\Service\DiagnosticLoggerInterface;
use Ucp\Sdk\Service\PublicRequestUriResolverInterface;
use Ucp\Sdk\Service\RuntimeConfigResolverInterface;
use Ucp\Sdk\Symfony\Bridge\SymfonyHttpBridge;

/**
 * Sends each tool's `tools/call` through a real SDK kernel and the SDK's own MCP binding, so the
 * test pins the operation the SDK runs for what an agent sends to the tool.
 *
 * @internal
 */
#[CoversClass(UcpCartCancelTool::class)]
#[CoversClass(UcpCartCreateTool::class)]
#[CoversClass(UcpCartGetTool::class)]
#[CoversClass(UcpCartUpdateTool::class)]
#[CoversClass(UcpCatalogGetProductTool::class)]
#[CoversClass(UcpCatalogLookupTool::class)]
#[CoversClass(UcpCatalogSearchTool::class)]
#[CoversClass(UcpCheckoutCancelTool::class)]
#[CoversClass(UcpCheckoutCompleteTool::class)]
#[CoversClass(UcpCheckoutCreateTool::class)]
#[CoversClass(UcpCheckoutGetTool::class)]
#[CoversClass(UcpCheckoutUpdateTool::class)]
#[CoversClass(UcpOrderGetTool::class)]
final class UcpMcpToolOperationTest extends TestCase
{
    private const META = ['ucp-agent' => ['profile' => 'https://agent.example/profile']];

    private ?OperationCall $resolved = null;

    private UcpKernel $kernel;

    protected function setUp(): void
    {
        $binding = new McpTransportBinding(new OperationRegistry([
            new CatalogModule($this->createMock(CatalogProviderInterface::class)),
            new CartModule($this->createMock(CartProviderInterface::class)),
            new CheckoutModule($this->createMock(CheckoutProviderInterface::class)),
            new OrderModule($this->createMock(OrderProviderInterface::class)),
        ]));

        $stage = $this->createMock(PipelineStageInterface::class);
        $stage->method('order')->willReturn(0);
        $stage->method('process')->willReturnCallback(function (RequestContext $context) use ($binding): TransportResponse {
            $this->resolved = $binding->resolve($context);

            return new TransportResponse(Transport::Mcp, new HttpResponse(200, [], '{"jsonrpc":"2.0","id":1,"result":{"structuredContent":{"ucp":{"status":"success"}}}}'));
        });

        $uris = $this->createMock(PublicRequestUriResolverInterface::class);
        $uris->method('resolve')->willReturnCallback(static fn (HttpRequest $request): string => $request->absoluteUri);

        $configs = $this->createMock(RuntimeConfigResolverInterface::class);
        $configs->method('resolve')->willReturn(RuntimeConfig::builder('https://shop.example')->build());

        $this->kernel = new UcpKernel([$stage], $uris, $configs, new ResponseEnvelopeAssembler(), new RestErrorRenderer(), new JsonRpcErrorRenderer(), $this->createMock(DiagnosticLoggerInterface::class));
    }

    /**
     * @param \Closure(UcpMcpToolContext): (McpToolResult|string) $invoke    the tool, called with the arguments core's MCP server decoded from $arguments
     * @param array<string, mixed>                                $arguments the `tools/call` arguments the agent sent
     * @param array<string, mixed>                                $payload
     */
    #[DataProvider('toolCalls')]
    #[Test]
    public function testTheSdkRunsTheOperationTheBindingNamesForTheTool(\Closure $invoke, string $tool, array $arguments, string $operation, ?string $resourceId, array $payload): void
    {
        $result = $invoke($this->toolContext($tool, $arguments));

        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertFalse($result->isError());
        self::assertNotNull($this->resolved);
        self::assertSame($operation, $this->resolved->operation);
        self::assertSame($resourceId, $this->resolved->resourceId);
        self::assertSame($payload, $this->resolved->payload);
    }

    /**
     * @return iterable<string, array{\Closure(UcpMcpToolContext): (McpToolResult|string), string, array<string, mixed>, string, string|null, array<string, mixed>}>
     */
    public static function toolCalls(): iterable
    {
        yield 'search_catalog sends the catalog request' => [
            static fn (UcpMcpToolContext $context) => (new UcpCatalogSearchTool($context))(self::META, ['query' => 'shoes']),
            'search_catalog',
            ['meta' => self::META, 'catalog' => ['query' => 'shoes']],
            'search_catalog',
            null,
            ['query' => 'shoes'],
        ];
        yield 'lookup_catalog sends the ids' => [
            static fn (UcpMcpToolContext $context) => (new UcpCatalogLookupTool($context))(self::META, ['ids' => ['p-1', 'p-2']]),
            'lookup_catalog',
            ['meta' => self::META, 'catalog' => ['ids' => ['p-1', 'p-2']]],
            'lookup_catalog',
            null,
            ['ids' => ['p-1', 'p-2']],
        ];
        yield 'get_product sends the id and the selected options' => [
            static fn (UcpMcpToolContext $context) => (new UcpCatalogGetProductTool($context))(self::META, ['id' => 'p-1', 'selected' => [['name' => 'Color', 'label' => 'Red']]]),
            'get_product',
            ['meta' => self::META, 'catalog' => ['id' => 'p-1', 'selected' => [['name' => 'Color', 'label' => 'Red']]]],
            'get_product',
            null,
            ['id' => 'p-1', 'selected' => [['name' => 'Color', 'label' => 'Red']]],
        ];
        yield 'create_cart sends the cart' => [
            static fn (UcpMcpToolContext $context) => (new UcpCartCreateTool($context))(self::META, ['line_items' => [['item' => ['id' => 'p-1'], 'quantity' => 1]]], false),
            'create_cart',
            ['meta' => self::META, 'cart' => ['line_items' => [['item' => ['id' => 'p-1'], 'quantity' => 1]]], 'dryRun' => false],
            'create_cart',
            null,
            ['line_items' => [['item' => ['id' => 'p-1'], 'quantity' => 1]]],
        ];
        yield 'get_cart sends the cart id' => [
            static fn (UcpMcpToolContext $context) => (new UcpCartGetTool($context))(self::META, 'cart-1'),
            'get_cart',
            ['meta' => self::META, 'id' => 'cart-1'],
            'get_cart',
            'cart-1',
            [],
        ];
        yield 'update_cart sends the cart id and the cart' => [
            static fn (UcpMcpToolContext $context) => (new UcpCartUpdateTool($context))(self::META, 'cart-1', ['line_items' => [], 'discounts' => ['codes' => ['SAVE10']]], false),
            'update_cart',
            ['meta' => self::META, 'id' => 'cart-1', 'cart' => ['line_items' => [], 'discounts' => ['codes' => ['SAVE10']]], 'dryRun' => false],
            'update_cart',
            'cart-1',
            ['line_items' => [], 'discounts' => ['codes' => ['SAVE10']]],
        ];
        yield 'cancel_cart sends the cart id' => [
            static fn (UcpMcpToolContext $context) => (new UcpCartCancelTool($context))(self::META, 'cart-1', false),
            'cancel_cart',
            ['meta' => self::META, 'id' => 'cart-1', 'dryRun' => false],
            'cancel_cart',
            'cart-1',
            [],
        ];
        yield 'create_checkout sends the checkout' => [
            static fn (UcpMcpToolContext $context) => (new UcpCheckoutCreateTool($context))(self::META, ['line_items' => [['item' => ['id' => 'p-1'], 'quantity' => 1]]]),
            'create_checkout',
            ['meta' => self::META, 'checkout' => ['line_items' => [['item' => ['id' => 'p-1'], 'quantity' => 1]]]],
            'create_checkout',
            null,
            ['line_items' => [['item' => ['id' => 'p-1'], 'quantity' => 1]]],
        ];
        yield 'get_checkout sends the checkout id' => [
            static fn (UcpMcpToolContext $context) => (new UcpCheckoutGetTool($context))(self::META, 'checkout-1'),
            'get_checkout',
            ['meta' => self::META, 'id' => 'checkout-1'],
            'get_checkout',
            'checkout-1',
            [],
        ];
        yield 'update_checkout sends the checkout id and the checkout' => [
            static fn (UcpMcpToolContext $context) => (new UcpCheckoutUpdateTool($context))(self::META, 'checkout-1', ['line_items' => [], 'discounts' => ['codes' => ['SAVE10']]]),
            'update_checkout',
            ['meta' => self::META, 'id' => 'checkout-1', 'checkout' => ['line_items' => [], 'discounts' => ['codes' => ['SAVE10']]]],
            'update_checkout',
            'checkout-1',
            ['line_items' => [], 'discounts' => ['codes' => ['SAVE10']]],
        ];
        yield 'complete_checkout sends the checkout id and the payment' => [
            static fn (UcpMcpToolContext $context) => (new UcpCheckoutCompleteTool($context))(self::META, 'checkout-1', ['payment' => ['instruments' => [['id' => 'i-1', 'handler_id' => 'invoice', 'type' => 'offline']]]]),
            'complete_checkout',
            ['meta' => self::META, 'id' => 'checkout-1', 'checkout' => ['payment' => ['instruments' => [['id' => 'i-1', 'handler_id' => 'invoice', 'type' => 'offline']]]]],
            'complete_checkout',
            'checkout-1',
            ['payment' => ['instruments' => [['id' => 'i-1', 'handler_id' => 'invoice', 'type' => 'offline']]]],
        ];
        yield 'cancel_checkout sends the checkout id' => [
            static fn (UcpMcpToolContext $context) => (new UcpCheckoutCancelTool($context))(self::META, 'checkout-1'),
            'cancel_checkout',
            ['meta' => self::META, 'id' => 'checkout-1'],
            'cancel_checkout',
            'checkout-1',
            [],
        ];
        yield 'get_order sends the order id' => [
            static fn (UcpMcpToolContext $context) => (new UcpOrderGetTool($context))(self::META, 'order-1'),
            'get_order',
            ['meta' => self::META, 'id' => 'order-1'],
            'get_order',
            'order-1',
            [],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function toolContext(string $tool, array $arguments): UcpMcpToolContext
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST, content: json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ], \JSON_THROW_ON_ERROR)));

        return new UcpMcpToolContext($this->kernel, new SymfonyHttpBridge(), $requestStack, $this->createMock(Connection::class), $this->createMock(LoggerInterface::class), true);
    }
}
