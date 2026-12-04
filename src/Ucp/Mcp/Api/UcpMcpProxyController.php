<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Mcp\Api;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Mcp\UcpMcpToolset;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Http\TransportRequest;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\Operation\McpTransportBinding;
use Ucp\Sdk\Kernel\Operation\OperationRegistry;
use Ucp\Sdk\Kernel\UcpKernel;
use Ucp\Sdk\Symfony\Bridge\SymfonyHttpBridge;

/**
 * Serves `/ucp/mcp` from core's Store API MCP server, with the sales channel's access key kept
 * server-side.
 *
 * A UCP tool's `tools/call` is checked by the SDK kernel the tool hands it to (see
 * UcpMcpToolContext). Every other message -- the MCP session methods (`initialize`, `tools/list`,
 * notifications) and calls to core's own toolsets -- is checked here with
 * `UcpKernel::authenticate()` before core's MCP server sees it: platforms sign every request
 * (`signatures.md`, "When Signatures Apply"), and under the strict policy an unsigned one is
 * refused. Checking a UCP tool call here as well would consume its signature nonce twice.
 *
 * @internal
 */
#[Package('checkout')]
final class UcpMcpProxyController
{
    /**
     * @param EntityRepository<\Shopware\Core\System\SalesChannel\SalesChannelCollection> $salesChannelRepository
     */
    public function __construct(
        private readonly HttpKernelInterface $httpKernel,
        private readonly SalesChannelDomainResolver $domainResolver,
        private readonly EntityRepository $salesChannelRepository,
        private readonly UcpConfigService $configService,
        private readonly ShopwareVersionDetector $versionDetector,
        private readonly RuntimeConfig $sdkConfiguration,
        private readonly UcpKernel $ucpKernel,
        private readonly SymfonyHttpBridge $httpBridge,
        private readonly OperationRegistry $operations,
    ) {
    }

    #[Route(
        path: '/ucp/mcp',
        name: 'swag_agentic_commerce.ucp.mcp.proxy',
        defaults: [
            PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID, StoreApiRouteScope::ID],
            'auth_required' => false,
        ],
        methods: [Request::METHOD_GET, Request::METHOD_POST, Request::METHOD_DELETE, Request::METHOD_OPTIONS],
    )]
    public function proxy(Request $request): Response
    {
        $salesChannel = $this->resolveSalesChannel($request);
        if (null === $salesChannel) {
            return $this->errorResponse('UCP MCP is not available for this host.', Response::HTTP_NOT_FOUND);
        }

        $config = $this->configService->getConfig($salesChannel['salesChannelId']);
        if (
            !$config->active
            || !\in_array(Transport::Mcp, $config->runtimeTransports($this->versionDetector->supportsStoreApiMcp()), true)
        ) {
            return $this->errorResponse('UCP MCP is not available for this host.', Response::HTTP_NOT_FOUND);
        }

        if ($request->isMethod(Request::METHOD_OPTIONS)) {
            return $this->dispatchToStoreApiMcp($request, $salesChannel['accessKey']);
        }

        if (\strlen($request->getContent()) > $this->sdkConfiguration->security->maxRequestBodyBytes) {
            return $this->errorResponse(
                'Request body exceeds the maximum allowed size.',
                Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
                [['type' => 'error', 'content' => '$.body exceeds the maximum allowed size']],
            );
        }

        if (!$this->isUcpToolCall($request->getContent())) {
            $refusal = $this->ucpKernel->authenticate(new TransportRequest(Transport::Mcp, $this->httpBridge->toSdkRequest($request)));
            if (null !== $refusal) {
                return SymfonyHttpBridge::toSymfonyResponse($refusal->response);
            }
        }

        return $this->dispatchToStoreApiMcp($request, $salesChannel['accessKey']);
    }

    /**
     * Whether the message is a `tools/call` of a UCP tool, which the SDK kernel checks itself.
     * Anything this cannot read as one is authenticated here, so a malformed body is refused by the
     * kernel rather than forwarded.
     */
    private function isUcpToolCall(string $body): bool
    {
        try {
            $message = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        $name = \is_array($message) && McpTransportBinding::METHOD === ($message['method'] ?? null) && \is_array($message['params'] ?? null)
            ? ($message['params']['name'] ?? null)
            : null;

        return \is_string($name) && null !== $this->operations->byToolName($name);
    }

    private function dispatchToStoreApiMcp(Request $request, string $accessKey): Response
    {
        $this->pinUcpToolset($request);

        $subRequest = Request::create(
            '/store-api/_mcp'.('' !== $request->getQueryString() ? '?'.$request->getQueryString() : ''),
            $request->getMethod(),
            [],
            [],
            [],
            $request->server->all(),
            $request->getContent(),
        );
        $subRequest->headers->replace($request->headers->all());

        // Keep the key server-side: clients discover /ucp/mcp, while this
        // internal sub-request authenticates against /store-api/_mcp.
        $subRequest->headers->set(PlatformRequest::HEADER_ACCESS_KEY, $accessKey);
        $subRequest->headers->remove('sw-secret-access-key');
        $subRequest->headers->remove('cookie');

        return $this->httpKernel->handle($subRequest, HttpKernelInterface::SUB_REQUEST);
    }

    /**
     * Core reads the pinned toolsets from the main request's query and ignores sub-requests, so the
     * pin goes on this request. Only the query bag changes, so the signed URI stays as the client sent it.
     */
    private function pinUcpToolset(Request $request): void
    {
        $requested = $request->query->all()[UcpMcpToolset::QUERY_PARAMETER] ?? '';
        $toolsets = \is_string($requested) ? array_filter(array_map(trim(...), explode(',', $requested)), static fn (string $name): bool => '' !== $name) : [];

        if (!\in_array(UcpMcpToolset::NAME, $toolsets, true)) {
            $toolsets[] = UcpMcpToolset::NAME;
        }

        $request->query->set(UcpMcpToolset::QUERY_PARAMETER, implode(',', array_unique($toolsets)));
    }

    /**
     * @return array{salesChannelId: string, accessKey: string}|null
     */
    private function resolveSalesChannel(Request $request): ?array
    {
        $resolution = $this->domainResolver->resolveByRequest($request);
        if (null === $resolution) {
            return null;
        }

        $salesChannel = $this->salesChannelRepository
            ->search(new Criteria([$resolution->salesChannelId]), Context::createDefaultContext())
            ->getEntities()
            ->first();

        if (!$salesChannel instanceof SalesChannelEntity) {
            return null;
        }

        $accessKey = $salesChannel->getAccessKey();
        if ('' === $accessKey) {
            return null;
        }

        return [
            'salesChannelId' => $resolution->salesChannelId,
            'accessKey' => $accessKey,
        ];
    }

    /**
     * @param list<array<string, string>>|null $messages
     */
    private function errorResponse(string $message, int $statusCode, ?array $messages = null): Response
    {
        return new Response(
            json_encode([
                'ucp' => [
                    'status' => 'error',
                ],
                'messages' => null !== $messages && [] !== $messages ? $messages : [[
                    'type' => 'error',
                    'content' => $message,
                ]],
            ], \JSON_THROW_ON_ERROR),
            $statusCode,
            ['Content-Type' => 'application/json'],
        );
    }
}
