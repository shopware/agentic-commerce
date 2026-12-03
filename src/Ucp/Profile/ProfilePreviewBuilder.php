<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Profile;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigResolver;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Ucp\Sdk\Domain\Profile\BusinessProfile;
use Ucp\Sdk\Domain\Security\AgentKeyDirectory;
use Ucp\Sdk\Domain\Security\ManagedSigningKey;
use Ucp\Sdk\Enum\SignatureAlgorithm;
use Ucp\Sdk\Protocol\ProtocolPackRegistry;
use Ucp\Sdk\Repository\ManagedSigningKeyRepositoryInterface;
use Ucp\Sdk\Service\ProfileBuilderInterface;
use Ucp\Sdk\Service\SigningKeyManagerInterface;

/**
 * Renders the profile document a sales channel's UCP config publishes at `/.well-known/ucp`, for
 * the admin. The config may be unsaved; nothing is persisted.
 *
 * A config that serves nothing -- inactive, every capability unticked, or no available transport
 * -- is answered `404` by discovery. The preview shows it as a profile without services,
 * capabilities and payment handlers instead, still carrying the channel's published keys.
 *
 * @internal
 */
#[Package('checkout')]
final class ProfilePreviewBuilder
{
    public function __construct(
        private readonly ShopwareRuntimeConfigResolver $runtimeConfigs,
        private readonly ProfileBuilderInterface $profileBuilder,
        private readonly ProtocolPackRegistry $packs,
        private readonly ManagedSigningKeyRepositoryInterface $signingKeys,
        private readonly SigningKeyManagerInterface $signingKeyManager,
    ) {
    }

    /**
     * @return array<array-key, mixed> the profile document, as discovery would serve it
     */
    public function build(UcpConfig $config, string $baseUri, string $salesChannelId): array
    {
        $runtimeConfig = $this->runtimeConfigs->forChannel($config, $salesChannelId, $baseUri);
        $keys = $this->publishedKeys($config->resolveBaseUri($baseUri), $salesChannelId);

        if (null === $runtimeConfig) {
            $pack = $this->packs->get(ShopwareRuntimeConfigResolver::PRIMARY_VERSION);

            return $pack->profileCodec()->encode(new BusinessProfile($pack->version()->value, keys: $keys));
        }

        $pack = $this->packs->get($runtimeConfig->protocol->primaryVersion);

        return $pack->profileCodec()->encode($this->profileBuilder->build($runtimeConfig, $pack, $keys));
    }

    /**
     * The keys discovery publishes for the channel: its active and retiring signing keys.
     */
    private function publishedKeys(string $baseUri, string $salesChannelId): AgentKeyDirectory
    {
        $publicKeys = [];

        foreach ($this->signingKeys->active($salesChannelId) as $record) {
            $algorithm = SignatureAlgorithm::tryFrom($record->algorithm);
            if (null === $algorithm) {
                continue;
            }

            $publicKeys[] = $this->signingKeyManager->toPublicKey(new ManagedSigningKey(
                $record->kid,
                $algorithm,
                $record->publicKeyPem,
                $record->privateKeyPem,
                $record->status->value,
            ));
        }

        return new AgentKeyDirectory($baseUri.'/.well-known/ucp', $publicKeys);
    }
}
