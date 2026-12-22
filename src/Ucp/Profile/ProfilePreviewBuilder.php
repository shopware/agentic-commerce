<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Profile;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Mcp\StoreApiMcpAvailability;
use Ucp\Sdk\Model\Profile\ProfileBuildInput;
use Ucp\Sdk\Service\ProfileBuilderInterface;

/** @internal */
#[Package('checkout')]
final class ProfilePreviewBuilder
{
    public function __construct(
        private readonly ProfileBuilderInterface $profileBuilder,
        private readonly StoreApiMcpAvailability $mcpAvailability,
        private readonly ProfileDraftConfig $draftConfig,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(UcpConfig $config, string $baseUri, ?string $tenantIdentifier = null): array
    {
        $mcpAvailable = $this->mcpAvailability->isAvailable($tenantIdentifier);

        return $this->draftConfig->during($config, fn (): array => $this->profileBuilder->build(new ProfileBuildInput(
            $config::ucpVersion(),
            $config->resolveBaseUri($baseUri),
            $config->runtimeTransports($mcpAvailable),
            transportEndpoints: $config->transportEndpoints($baseUri, $mcpAvailable),
            tenantIdentifier: $tenantIdentifier,
        ))->toArray());
    }
}
