<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Config;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Capability\UcpCapabilityCatalog;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Ucp\Sdk\Config\RuntimeConfig;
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
    public const PRIMARY_VERSION = UcpProtocolVersion::V20260825;

    /**
     * Every version is served side by side; the first is the primary one.
     *
     * @var non-empty-list<UcpProtocolVersion>
     */
    private const VERSIONS = [self::PRIMARY_VERSION, UcpProtocolVersion::V20260408];

    public function __construct(
        private readonly RuntimeConfig $configured,
        private readonly RequestSalesChannelResolver $salesChannelResolver,
        private readonly UcpConfigService $configService,
        private readonly ShopwareVersionDetector $versionDetector,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function resolve(HttpRequest $request): RuntimeConfig
    {
        $channel = $this->salesChannelResolver->resolve($request->absoluteUri) ?? throw self::notServed();
        $config = $this->configService->getConfig($channel->salesChannelId);

        // A channel without a domain, on `/store-api/_mcp`. The request host must not stand in:
        // it is the API's host, not the shop's.
        if ('' === $config->resolveBaseUri($channel->baseUrl)) {
            $servesSomething = [] !== $config->runtimeEnabledCapabilityDescriptors() && [] !== $config->runtimeTransports($this->versionDetector->supportsStoreApiMcp());

            throw $servesSomething ? self::withoutDomain() : self::notServed();
        }

        return $this->forChannel($config, $channel->salesChannelId, $channel->baseUrl) ?? throw self::notServed();
    }

    /**
     * The SDK configuration a sales channel with the given UCP admin config is served with, or null
     * when that config serves nothing. Also renders an unsaved config, for the admin's preview.
     */
    public function forChannel(UcpConfig $config, string $salesChannelId, string $baseUrl): ?RuntimeConfig
    {
        $storeApiMcpAvailable = $this->versionDetector->supportsStoreApiMcp();

        // The SDK reads an empty capability list as "serve everything" and refuses an empty
        // transport list, so a channel that serves nothing -- inactive, every capability
        // unticked, or MCP alone without Store API MCP -- has no configuration at all.
        $baseUri = $config->resolveBaseUri($baseUrl);
        $capabilities = $this->withoutIdentityLinkingOverHttp($config->runtimeEnabledCapabilityDescriptors(), $baseUri, $salesChannelId);
        $transports = $config->runtimeTransports($storeApiMcpAvailable);
        if ([] === $capabilities || [] === $transports) {
            return null;
        }

        $configured = $this->configured;

        return $configured->toBuilder()
            ->withTenantId($salesChannelId)
            ->withProtocol($configured->protocol
                ->withBaseUri($baseUri)
                ->withPrimaryVersion(self::VERSIONS[0], self::VERSIONS)
                ->withEnabledCapabilities($capabilities))
            ->withSecurity($configured->security
                ->withSignaturePolicy(SignaturePolicy::from($config->signaturePolicy))
                ->withPlatformPolicy(PlatformPolicy::from($config->platformPolicy))
                ->withAllowedProfileHosts($config->allowedProfileHosts($baseUrl))
                ->withAllowedAgentDomains($config->allowedAgentDomains($baseUrl)))
            ->withTransport($configured->transport
                ->withEnabled($transports, $config->transportEndpoints($baseUrl, $storeApiMcpAvailable))
                // `/ucp/mcp` serves the primary version; every other version advertises its own route.
                ->withVersionEndpoints(array_replace_recursive(
                    $configured->transport->versionEndpoints,
                    $config->versionTransportEndpoints($baseUrl, $storeApiMcpAvailable, \array_slice(self::VERSIONS, 1)),
                ))
                ->withAllowedEmbeddedOrigins($config->embeddedAllowedOrigins)
                ->withEmbeddedFrameAncestors($config->embeddedFrameAncestors))
            ->withIdempotency($configured->idempotency
                ->withRequired($config->idempotencyRequired))
            ->build();
    }

    /**
     * Identity linking is served only on an https base URI. The base URI is the OAuth issuer, which
     * RFC 8414 section 2 requires to be https, and the SDK's `OAuthServerMetadata` refuses anything
     * else, so the metadata endpoint would answer 500. Leaving the capability out instead stops the
     * profile from advertising it, makes every OAuth endpoint answer 404 and skips bearer-token
     * verification (the SDK's `OAuthController` and `IdentityStage` read the same list).
     *
     * @param list<string> $capabilities
     *
     * @return list<string>
     */
    private function withoutIdentityLinkingOverHttp(array $capabilities, string $baseUri, string $salesChannelId): array
    {
        if (str_starts_with($baseUri, 'https://') || !\in_array(UcpCapabilityCatalog::DESCRIPTOR_IDENTITY_LINKING, $capabilities, true)) {
            return $capabilities;
        }

        $this->logger->warning('UCP identity linking is not served on sales channel {salesChannelId}: its base URI {baseUri} is not https, and RFC 8414 requires an https OAuth issuer. Serve the channel on an https domain, or set an https profileDomain.', [
            'salesChannelId' => $salesChannelId,
            'baseUri' => $baseUri,
        ]);

        return array_values(array_diff($capabilities, [UcpCapabilityCatalog::DESCRIPTOR_IDENTITY_LINKING]));
    }

    private static function withoutDomain(): UcpProtocolException
    {
        return new UcpProtocolException(
            ProtocolErrorCode::EndpointNotFound,
            'The sales channel of this access key has no domain. Set its UCP profile domain to the URL of the shop: bin/console ucp:config:set --sales-channel=<id> --profile-domain=<URL>.',
        );
    }

    private static function notServed(): UcpProtocolException
    {
        return new UcpProtocolException(ProtocolErrorCode::EndpointNotFound);
    }
}
