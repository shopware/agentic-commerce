<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Config;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Ucp\Sdk\Config\IdempotencyConfig;
use Ucp\Sdk\Config\ProtocolConfig;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Config\SecurityConfig;
use Ucp\Sdk\Config\TransportConfig;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Enum\PlatformPolicy;
use Ucp\Sdk\Enum\SignaturePolicy;
use Ucp\Sdk\Enum\UcpProtocolVersion;
use Ucp\Sdk\Error\ProtocolErrorCode;
use Ucp\Sdk\Error\UcpProtocolException;
use Ucp\Sdk\Service\RuntimeConfigResolverInterface;

/**
 * The SDK configuration of the sales channel a request addresses, from its UCP admin config.
 *
 * Everything the admin config does not cover -- signing keys, webhooks, OAuth, discovery, the
 * signature lifetime and body limits -- comes from the `ucp_sdk` bundle configuration.
 *
 * @internal
 */
#[Package('framework')]
final class ShopwareRuntimeConfigResolver implements RuntimeConfigResolverInterface
{
    /**
     * Every version is served side by side; the first is the primary one.
     *
     * @var non-empty-list<UcpProtocolVersion>
     */
    private const VERSIONS = [UcpProtocolVersion::V20260825, UcpProtocolVersion::V20260408];

    public function __construct(
        private readonly RuntimeConfig $configured,
        private readonly SalesChannelDomainResolver $domainResolver,
        private readonly UcpConfigService $configService,
        private readonly ShopwareVersionDetector $versionDetector,
    ) {
    }

    public function resolve(HttpRequest $request): RuntimeConfig
    {
        $channel = $this->domainResolver->resolveByAbsoluteUri($request->absoluteUri) ?? throw self::notServed();
        $config = $this->configService->getConfig($channel->salesChannelId);
        $storeApiMcpAvailable = $this->versionDetector->supportsStoreApiMcp();

        // The SDK reads an empty capability list as "serve everything" and refuses an empty
        // transport list, so a channel that serves nothing -- inactive, every capability
        // unticked, or MCP alone without Store API MCP -- has to be refused here.
        $capabilities = $config->runtimeEnabledCapabilityDescriptors();
        $transports = $config->runtimeTransports($storeApiMcpAvailable);
        if ([] === $capabilities || [] === $transports) {
            throw self::notServed();
        }

        $configured = $this->configured;

        return $configured->toBuilder()
            ->withTenantId($channel->salesChannelId)
            ->withProtocol(new ProtocolConfig(
                $config->resolveBaseUri($channel->baseUrl),
                self::VERSIONS[0],
                self::VERSIONS,
                $capabilities,
                $configured->protocol->externalSupportedVersions,
            ))
            ->withSecurity(new SecurityConfig(
                SignaturePolicy::from($config->signaturePolicy),
                $configured->security->responseSigningEnabled,
                $configured->security->signatureMaxLifetimeSeconds,
                PlatformPolicy::from($config->platformPolicy),
                $config->allowedProfileHosts($channel->baseUrl),
                $config->allowedAgentDomains($channel->baseUrl),
                $configured->security->maxRequestBodyBytes,
                $configured->security->ap2Enabled,
            ))
            ->withTransport(new TransportConfig(
                $transports,
                $config->transportEndpoints($channel->baseUrl, $storeApiMcpAvailable),
                $config->embeddedAllowedOrigins,
                $configured->transport->versionEndpoints,
            ))
            ->withIdempotency(new IdempotencyConfig(
                $config->idempotencyRequired,
                $configured->idempotency->ttlSeconds,
                $configured->idempotency->maxStoredResponseBytes,
            ))
            ->build();
    }

    private static function notServed(): UcpProtocolException
    {
        return new UcpProtocolException(ProtocolErrorCode::EndpointNotFound);
    }
}
