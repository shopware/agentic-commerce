<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Mcp;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Exception\ResourceNotFoundException;

/**
 * The sales channel of a request sent straight to `/store-api/_mcp`. The Store API takes it from
 * `sw-access-key`, so the host of the request must not select another one. Behind `/ucp/mcp` the
 * proxy resolves the host itself and passes on the key of that channel.
 *
 * @internal
 */
#[Package('checkout')]
final class StoreApiMcpSalesChannel
{
    private const ENDPOINT = '/store-api/_mcp';

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly UcpConfigService $configService,
    ) {
    }

    public function id(): ?string
    {
        $mainRequest = $this->requestStack->getMainRequest();
        if (null === $mainRequest || self::ENDPOINT !== $mainRequest->getPathInfo()) {
            return null;
        }

        $salesChannelId = $mainRequest->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID);

        return \is_string($salesChannelId) && '' !== $salesChannelId ? $salesChannelId : null;
    }

    public function assertUcpIsActive(): void
    {
        $salesChannelId = $this->id();
        if (null === $salesChannelId) {
            return;
        }

        $config = $this->configService->getConfig($salesChannelId);
        if (!$config->active) {
            throw new ResourceNotFoundException('UCP is not active for the sales channel of this access key.');
        }

        // Core serves this endpoint, so only the setting of the sales channel is left to check.
        if (!\in_array(Transport::Mcp, $config->runtimeTransports(storeApiMcpAvailable: true), true)) {
            throw new ResourceNotFoundException('The UCP MCP transport is not active for the sales channel of this access key.');
        }
    }
}
