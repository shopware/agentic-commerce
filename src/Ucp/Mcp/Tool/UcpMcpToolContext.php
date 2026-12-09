<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Swag\AgenticCommerce\Ucp\Mcp\Api\UcpMcpProxyController;
use Swag\AgenticCommerce\Ucp\Mcp\UcpMcpToolset;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Domain\Http\HttpResponse;
use Ucp\Sdk\Domain\Http\TransportRequest;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Error\ProtocolErrorCatalog;
use Ucp\Sdk\Error\ProtocolErrorCode;
use Ucp\Sdk\Error\UcpProtocolException;
use Ucp\Sdk\Kernel\Operation\McpTransportBinding;
use Ucp\Sdk\Kernel\UcpKernel;
use Ucp\Sdk\Symfony\Bridge\SymfonyHttpBridge;

/**
 * Runs the `tools/call` a UCP tool was invoked for through the SDK kernel, and renders the answer
 * as a core MCP tool result.
 *
 * Core's MCP server owns the session -- `initialize`, `tools/list`, which tool a `tools/call`
 * reaches -- and the SDK owns the operation. The kernel gets the HTTP request the client sent, not
 * the tool's arguments: the request signature covers that body, so only the bytes the agent signed
 * can be verified, and the kernel reads `meta`, `id` and the resource object from them exactly as
 * the UCP MCP binding names them. The call therefore gets the same signature verification, agent
 * profile, negotiation, idempotency, schema validation and error rendering as REST.
 *
 * The main request is the one on `/ucp/mcp` or `/ucp/{version}/mcp`, so the call carries the
 * protocol version that route names, as the proxy's check of the session methods does.
 *
 * @internal
 */
#[Package('checkout')]
final class UcpMcpToolContext
{
    private readonly bool $toolResults;

    /**
     * @param bool|null $toolResults whether to return `McpToolResult`; null follows {@see UcpMcpToolset::toolsReturnToolResults()}
     */
    public function __construct(
        private readonly UcpKernel $kernel,
        private readonly SymfonyHttpBridge $httpBridge,
        private readonly RequestStack $requestStack,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        ?bool $toolResults = null,
    ) {
        $this->toolResults = $toolResults ?? UcpMcpToolset::toolsReturnToolResults();
    }

    /**
     * Runs the call that invoked `$tool`.
     *
     * A dry run runs the operation for real inside a database transaction that is always rolled
     * back -- the mechanism of core's own admin write tools (`McpToolResponse::executeWithDryRun`)
     * -- so the agent gets genuine validation and a genuine result shape. It only covers Shopware's
     * database: see docs/mcp-dry-run.md. The SDK's storage is a connection of its own, so the
     * idempotency key of a dry run is spent like any other; `dryRun` is part of the call, and a
     * commit with the same key is a different call (`idempotency_conflict`).
     *
     * @param bool|null $dryRun whether to roll the call back; null for a read-only tool, which never mutates
     */
    public function call(string $tool, ?bool $dryRun = null): McpToolResult|string
    {
        try {
            $request = $this->requestStack->getMainRequest()
                ?? throw new \LogicException(\sprintf('The UCP tool "%s" was invoked outside an HTTP request.', $tool));
            $body = $request->getContent();
            self::assertCallsTool($body, $tool);

            $transportRequest = new TransportRequest(Transport::Mcp, $this->httpBridge->toSdkRequest($request), UcpMcpProxyController::routeVersion($request));

            if (true !== $dryRun) {
                return $this->render($this->kernel->handle($transportRequest)->response, $dryRun);
            }

            $this->connection->beginTransaction();

            try {
                $response = $this->kernel->handle($transportRequest)->response;
            } finally {
                $rollbackError = $this->rollBack();
            }
        } catch (\Throwable $exception) {
            return $this->failure($exception);
        }

        if (null !== $rollbackError) {
            $this->logger->error('UCP MCP dry-run rollback failed.', ['exception' => $rollbackError]);

            return $this->renderFailure('Dry-run rollback failed, so the operation may have been committed.', ProtocolErrorCode::InternalError->value, []);
        }

        return $this->render($response, true);
    }

    /**
     * Renders a failure the kernel never saw, such as a tool invoked without a request.
     *
     * Every throwable is logged first. Anything that does not name a UCP code is reported with the
     * SDK's generic wording, so no internals reach an unauthenticated MCP client.
     */
    public function failure(\Throwable $exception): McpToolResult|string
    {
        $this->logger->error('UCP MCP tool call failed.', ['exception' => $exception]);

        $error = ProtocolErrorCatalog::resolve($exception);

        return $this->renderFailure($error->content, $error->descriptor->ucpCode, ['severity' => $error->descriptor->severity->value]);
    }

    /**
     * The kernel only knows the call from the request body, so the body has to be the call that
     * reached this tool; anything else would run an operation the agent did not ask this tool for.
     */
    private static function assertCallsTool(string $body, string $tool): void
    {
        try {
            $message = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $message = null;
        }

        $params = \is_array($message) && McpTransportBinding::METHOD === ($message['method'] ?? null) ? ($message['params'] ?? null) : null;

        if (!\is_array($params) || $tool !== ($params['name'] ?? null)) {
            throw new UcpProtocolException(ProtocolErrorCode::InvalidRequest, \sprintf('The tool "%s" runs only for a single tools/call request that names it.', $tool));
        }
    }

    /**
     * Turns the kernel's JSON-RPC answer into a tool result.
     *
     * A `result` carries the UCP response in `structuredContent`; with `isError` it is a business
     * outcome (an unknown cart, a refused line item), whose first message names the error. An
     * `error` is a transport failure (a bad signature, an invalid request), with the UCP code in
     * `error.data`.
     */
    private function render(HttpResponse $response, ?bool $dryRun): McpToolResult|string
    {
        try {
            $message = json_decode($response->body, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $message = null;
        }

        $result = \is_array($message) ? ($message['result'] ?? null) : null;
        $envelope = \is_array($result) ? ($result['structuredContent'] ?? null) : null;

        if (\is_array($envelope)) {
            if (true === ($result['isError'] ?? false)) {
                return $this->businessOutcome($envelope);
            }

            return $this->result($envelope, null === $dryRun ? [] : ['dryRun' => $dryRun]);
        }

        $error = \is_array($message) ? ($message['error'] ?? null) : null;
        if (!\is_array($error)) {
            return $this->failure(new \UnexpectedValueException(\sprintf('The UCP kernel answered a tools/call with neither a result nor an error (HTTP %d).', $response->statusCode)));
        }

        $data = \is_array($error['data'] ?? null) ? $error['data'] : [];
        $code = \is_string($data['code'] ?? null) ? $data['code'] : ProtocolErrorCode::InternalError->value;
        unset($data['code'], $data['content']);

        return $this->renderFailure(\is_string($error['message'] ?? null) ? $error['message'] : '', $code, $data);
    }

    /**
     * @param array<mixed> $envelope
     */
    private function businessOutcome(array $envelope): McpToolResult|string
    {
        $messages = \is_array($envelope['messages'] ?? null) ? $envelope['messages'] : [];
        $first = \is_array($messages[0] ?? null) ? $messages[0] : [];

        return $this->renderFailure(
            \is_string($first['content'] ?? null) ? $first['content'] : 'The operation could not be completed.',
            \is_string($first['code'] ?? null) ? $first['code'] : 'business_outcome',
            ['response' => $envelope],
        );
    }

    /**
     * @param array<mixed>         $data
     * @param array<string, mixed> $meta
     *
     * @see UcpMcpToolset::toolsReturnToolResults()
     */
    private function result(array $data, array $meta): McpToolResult|string
    {
        if ($this->toolResults) {
            return McpToolResult::success($data, $meta);
        }

        return json_encode(['success' => true] + $meta + ['data' => $data], \JSON_THROW_ON_ERROR);
    }

    /**
     * `code` is the UCP error code and the details are what else the SDK reported. That is how
     * core's McpToolResultParser reads the `{"success": false, "error": {…}}` string returned where
     * core has no McpToolResult, so both reach a client as the same structured error.
     *
     * @param array<mixed> $details
     */
    private function renderFailure(string $message, string $code, array $details): McpToolResult|string
    {
        if ($this->toolResults) {
            /* @var array<string, mixed> $details */
            return McpToolResult::failure($message, $code, $details);
        }

        return json_encode([
            'success' => false,
            'error' => ['message' => $message, 'code' => $code] + $details,
        ], \JSON_THROW_ON_ERROR);
    }

    private function rollBack(): ?\Throwable
    {
        try {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }

            return null;
        } catch (\Throwable $exception) {
            return $exception;
        }
    }
}
