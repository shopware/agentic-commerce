<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Swag\AgenticCommerce\Ucp\Mcp\Api\UcpMcpProxyController;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpMcpToolContext;
use Swag\AgenticCommerce\Ucp\Mcp\UcpMcpToolset;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Domain\Http\HttpResponse;
use Ucp\Sdk\Domain\Http\TransportResponse;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Enum\UcpProtocolVersion;
use Ucp\Sdk\Error\JsonRpcErrorRenderer;
use Ucp\Sdk\Error\ProtocolErrorCode;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Error\RestErrorRenderer;
use Ucp\Sdk\Error\UcpProtocolException;
use Ucp\Sdk\Kernel\Pipeline\PipelineStageInterface;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Kernel\ResponseEnvelopeAssembler;
use Ucp\Sdk\Kernel\UcpKernel;
use Ucp\Sdk\Service\DiagnosticLoggerInterface;
use Ucp\Sdk\Service\PublicRequestUriResolverInterface;
use Ucp\Sdk\Service\RuntimeConfigResolverInterface;
use Ucp\Sdk\Symfony\Bridge\SymfonyHttpBridge;

/**
 * Runs the tool context against a real SDK kernel whose only pipeline stage stands in for the
 * operation stages: it records what the kernel received and answers with $operationResult, or
 * throws $operationFailure for the kernel to render.
 *
 * @internal
 */
#[CoversClass(UcpMcpToolContext::class)]
final class UcpMcpToolContextTest extends TestCase
{
    private const CALL = '{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{"name":"get_cart","arguments":{"meta":{"ucp-agent":{"profile":"https://agent.example/profile"}},"id":"cart-1"}}}';

    /** @var array<string, mixed> */
    private array $operationResult = ['ucp' => ['version' => '2026-08-25', 'status' => 'success'], 'id' => 'cart-1'];

    private ?\Throwable $operationFailure = null;

    private ?RequestContext $kernelContext = null;

    /** @var list<string> */
    private array $events = [];

    private RequestStack $requestStack;

    private Connection&MockObject $connection;

    private LoggerInterface&MockObject $logger;

    private UcpKernel $kernel;

    protected function setUp(): void
    {
        $stage = $this->createMock(PipelineStageInterface::class);
        $stage->method('order')->willReturn(0);
        $stage->method('process')->willReturnCallback(function (RequestContext $context): TransportResponse {
            $this->kernelContext = $context;
            $this->events[] = 'kernel';

            if (null !== $this->operationFailure) {
                throw $this->operationFailure;
            }

            return new TransportResponse(Transport::Mcp, new HttpResponse(200, ['Content-Type' => 'application/json'], json_encode([
                'jsonrpc' => '2.0',
                'id' => 7,
                'result' => ['structuredContent' => $this->operationResult, 'content' => [['type' => 'text', 'text' => '…']]],
            ], \JSON_THROW_ON_ERROR)));
        });

        $uris = $this->createMock(PublicRequestUriResolverInterface::class);
        $uris->method('resolve')->willReturnCallback(static fn (HttpRequest $request): string => $request->absoluteUri);

        $configs = $this->createMock(RuntimeConfigResolverInterface::class);
        $configs->method('resolve')->willReturn(RuntimeConfig::builder('https://shop.example')->build());

        $this->kernel = new UcpKernel(
            [$stage],
            $uris,
            $configs,
            new ResponseEnvelopeAssembler(),
            new RestErrorRenderer(),
            new JsonRpcErrorRenderer(),
            $this->createMock(DiagnosticLoggerInterface::class),
        );

        $this->requestStack = new RequestStack();
        $this->requestStack->push(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST, content: self::CALL));

        $this->connection = $this->createMock(Connection::class);
        $this->connection->method('beginTransaction')->willReturnCallback(function (): void {
            $this->events[] = 'begin';
        });
        $this->connection->method('isTransactionActive')->willReturnCallback(fn (): bool => \in_array('begin', $this->events, true));
        $this->connection->method('rollBack')->willReturnCallback(function (): void {
            $this->events[] = 'rollback';
        });

        $this->logger = $this->createMock(LoggerInterface::class);
    }

    #[Test]
    public function testItHandsTheSignedRequestToTheKernelOnTheMcpTransport(): void
    {
        $request = Request::create(
            'https://shop.example/ucp/mcp?toolsets=ucp',
            Request::METHOD_POST,
            server: ['HTTP_SIGNATURE' => 'sig1=:abc:', 'HTTP_SIGNATURE_INPUT' => 'sig1=("@method")'],
            content: self::CALL,
        );
        $this->requestStack = new RequestStack();
        $this->requestStack->push($request);

        $this->toolContext()->call('get_cart');

        self::assertNotNull($this->kernelContext);
        self::assertSame(Transport::Mcp, $this->kernelContext->transport);
        self::assertSame('POST', $this->kernelContext->request->method);
        self::assertSame('https://shop.example/ucp/mcp?toolsets=ucp', $this->kernelContext->request->absoluteUri);
        self::assertSame('sig1=:abc:', $this->kernelContext->header('Signature'));
        self::assertSame(self::CALL, $this->kernelContext->request->body);
    }

    #[Test]
    public function testItHandsACallOnTheUnversionedRouteToTheKernelWithoutARouteVersion(): void
    {
        $this->toolContext()->call('get_cart');

        self::assertNotNull($this->kernelContext);
        self::assertNull($this->kernelContext->routeVersion, '/ucp/mcp serves the primary version.');
    }

    #[Test]
    public function testItHandsACallOnAVersionedRouteToTheKernelForThatVersion(): void
    {
        $request = Request::create('https://shop.example/ucp/2026-04-08/mcp', Request::METHOD_POST, content: self::CALL);
        $request->attributes->set(UcpMcpProxyController::VERSION_ATTRIBUTE, '2026-04-08');
        $this->requestStack = new RequestStack();
        $this->requestStack->push($request);

        $this->toolContext()->call('get_cart');

        self::assertNotNull($this->kernelContext);
        self::assertSame(UcpProtocolVersion::V20260408, $this->kernelContext->routeVersion);
    }

    #[Test]
    public function testItReturnsTheUcpResponseOfAReadOnlyCallWithoutADryRunFlag(): void
    {
        $result = $this->toolContext()->call('get_cart');

        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertFalse($result->isError());
        self::assertSame($this->operationResult, $result->data);
        self::assertSame([], $result->meta);
        self::assertSame(['kernel'], $this->events);
    }

    #[Test]
    public function testADryRunRunsTheCallInsideATransactionThatIsRolledBack(): void
    {
        $result = $this->toolContext()->call('get_cart', true);

        self::assertSame(['begin', 'kernel', 'rollback'], $this->events);
        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertSame($this->operationResult, $result->data);
        self::assertSame(['dryRun' => true], $result->meta);
    }

    #[Test]
    public function testACommitRunsTheCallWithoutATransaction(): void
    {
        $result = $this->toolContext()->call('get_cart', false);

        self::assertSame(['kernel'], $this->events);
        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertSame(['dryRun' => false], $result->meta);
    }

    #[Test]
    public function testADryRunThatFailsIsRolledBackAndReportedAsTheFailure(): void
    {
        $this->operationFailure = new UcpProtocolException(ProtocolErrorCode::InvalidRequest, 'The request does not match the operation schema.');

        $result = $this->toolContext()->call('get_cart', true);

        self::assertSame(['begin', 'kernel', 'rollback'], $this->events);
        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertSame('The request does not match the operation schema.', $result->error?->message);
    }

    #[Test]
    public function testAFailedRollbackIsReportedInsteadOfClaimingNothingWasCommitted(): void
    {
        $failure = new \RuntimeException('Connection lost.');
        $this->connection = $this->createMock(Connection::class);
        $this->connection->method('isTransactionActive')->willReturn(true);
        $this->connection->method('rollBack')->willThrowException($failure);
        $this->logger->expects(self::once())->method('error')->with('UCP MCP dry-run rollback failed.', ['exception' => $failure]);

        $result = $this->toolContext()->call('get_cart', true);

        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertSame('Dry-run rollback failed, so the operation may have been committed.', $result->error?->message);
        self::assertSame('internal_error', $result->error->code);
    }

    #[Test]
    public function testABusinessOutcomeIsAToolErrorThatCarriesTheUcpResponse(): void
    {
        $this->operationFailure = ResourceNotFoundException::forResource('cart', 'cart-1');

        $result = $this->toolContext()->call('get_cart');

        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertTrue($result->isError());
        self::assertSame('Cart "cart-1" was not found.', $result->error->message);
        self::assertSame('not_found', $result->error->code);
        $response = $result->error->details['response'] ?? null;
        self::assertIsArray($response);
        self::assertSame('error', $response['ucp']['status'] ?? null);
    }

    #[Test]
    public function testATransportErrorIsAToolErrorWithTheUcpCodeAndMessages(): void
    {
        $this->operationFailure = new UcpProtocolException(
            ProtocolErrorCode::InvalidRequest,
            'The request does not match the operation schema.',
            details: [['path' => '$.line_items', 'content' => 'The property line_items is required']],
        );

        $result = $this->toolContext()->call('get_cart');

        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertSame('The request does not match the operation schema.', $result->error?->message);
        self::assertSame('invalid_request', $result->error->code);
        $messages = $result->error->details['messages'] ?? null;
        self::assertIsArray($messages);
        self::assertCount(1, $messages);
    }

    #[Test]
    public function testAnInternalErrorKeepsItsDetailsFromTheAgent(): void
    {
        $this->operationFailure = new \RuntimeException('SQLSTATE[HY000]: secret table name');

        $result = $this->toolContext()->call('get_cart');

        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertSame('internal_error', $result->error?->code);
        self::assertStringNotContainsString('secret', $result->error->message);
    }

    #[Test]
    public function testItRefusesARequestThatCallsAnotherTool(): void
    {
        $result = $this->toolContext()->call('cancel_cart', false);

        self::assertSame([], $this->events, 'The kernel must not run the operation the body names for another tool.');
        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertSame('invalid_request', $result->error?->code);
        self::assertSame('The tool "cancel_cart" runs only for a single tools/call request that names it.', $result->error->message);
    }

    #[Test]
    public function testItRefusesARequestThatIsNotAToolsCall(): void
    {
        $this->requestStack = new RequestStack();
        $this->requestStack->push(Request::create('https://shop.example/ucp/mcp', Request::METHOD_POST, content: '[{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"get_cart"}}]'));

        $result = $this->toolContext()->call('get_cart');

        self::assertSame([], $this->events);
        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertSame('invalid_request', $result->error?->code);
    }

    #[Test]
    public function testAToolInvokedOutsideARequestFailsGenericallyAndIsLogged(): void
    {
        $this->requestStack = new RequestStack();
        $this->logger->expects(self::once())->method('error')->with('UCP MCP tool call failed.', self::callback(
            static fn (array $context): bool => $context['exception'] instanceof \LogicException,
        ));

        $result = $this->toolContext()->call('get_cart');

        self::assertInstanceOf(McpToolResult::class, $result);
        self::assertSame('internal_error', $result->error?->code);
        self::assertSame(['severity' => 'unrecoverable'], $result->error->details);
        self::assertStringNotContainsString('HTTP request', $result->error->message);
    }

    #[Test]
    public function testSuccessReturnsTheLegacyEnvelopeWhereCoreHasNoToolResult(): void
    {
        $this->operationResult = ['id' => 'cart-1'];

        $result = $this->toolContext(toolResults: false)->call('get_cart', false);

        self::assertSame('{"success":true,"dryRun":false,"data":{"id":"cart-1"}}', $result);
    }

    #[Test]
    public function testFailureReturnsTheLegacyEnvelopeWhereCoreHasNoToolResult(): void
    {
        $result = $this->toolContext(toolResults: false)->call('cancel_cart');

        self::assertSame(
            '{"success":false,"error":{"message":"The tool \"cancel_cart\" runs only for a single tools\/call request that names it.","code":"invalid_request","severity":"unrecoverable"}}',
            $result,
        );
    }

    #[Test]
    public function testTheToolsKeepTheLegacyEnvelopeUntilTheNextMajorFlagIsActive(): void
    {
        $this->operationResult = ['id' => 'cart-1'];

        $legacyEnvelope = Feature::fake([], fn (): McpToolResult|string => $this->toolContext(toolResults: null)->call('get_cart'));

        self::assertSame('{"success":true,"data":{"id":"cart-1"}}', $legacyEnvelope);
    }

    #[Test]
    public function testTheToolsReturnAToolResultOnceTheNextMajorFlagIsActiveWhereCoreHasIt(): void
    {
        $toolResult = Feature::fake(['v6.8.0.0'], fn (): McpToolResult|string => $this->toolContext(toolResults: null)->call('get_cart'));

        self::assertSame(UcpMcpToolset::coreSupportsToolResults(), $toolResult instanceof McpToolResult);
    }

    private function toolContext(?bool $toolResults = true): UcpMcpToolContext
    {
        return new UcpMcpToolContext($this->kernel, new SymfonyHttpBridge(), $this->requestStack, $this->connection, $this->logger, $toolResults);
    }
}
