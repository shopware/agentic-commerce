<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Admin\SigningKey;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Security\ManagedSigningKey;
use Ucp\Sdk\Enum\SignatureAlgorithm;
use Ucp\Sdk\Repository\ManagedSigningKeyRepositoryInterface;
use Ucp\Sdk\Repository\Record\SigningKeyRecord;
use Ucp\Sdk\Repository\Record\SigningKeyStatus;
use Ucp\Sdk\Service\SigningKeyManagerInterface;

/**
 * Manages a sales channel's signing keys. The sales-channel id is the SDK tenant; null is the
 * default tenant.
 *
 * @internal
 */
#[Package('framework')]
final class UcpSigningKeyService
{
    /**
     * URL- and JWK-safe character set for a key id (also admits the auto-generated "key-<YmdHis>" default).
     */
    private const KID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    public function __construct(
        private readonly ManagedSigningKeyRepositoryInterface $repository,
        private readonly SigningKeyManagerInterface $signingKeyManager,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(?string $salesChannelId = null): array
    {
        return array_map(
            fn (SigningKeyRecord $key): array => [
                'kid' => $key->kid,
                'algorithm' => $key->algorithm,
                'keyType' => $key->keyType,
                'use' => $key->use,
                'status' => $key->status->value,
                'curve' => $key->curve,
                'createdAt' => self::isoDate($key->createdAt),
                'retireAt' => self::isoDate($key->retireAt),
                'publicKey' => $this->publicJwk($key),
            ],
            $this->repository->all($salesChannelId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function create(?string $salesChannelId, ?string $kid = null, string $algorithm = 'ES256'): array
    {
        if (null === SigningKeyAlgorithm::tryFrom($algorithm)) {
            throw UcpSigningKeyException::invalidAlgorithm($algorithm, SigningKeyAlgorithm::values());
        }

        if (null !== $kid && '' !== $kid && 1 !== preg_match(self::KID_PATTERN, $kid)) {
            throw UcpSigningKeyException::invalidKid('only letters, digits, dot, underscore and hyphen are allowed, with a maximum length of 64 characters');
        }

        $signatureAlgorithm = SignatureAlgorithm::from($algorithm);
        $key = $this->signingKeyManager->generate($kid ?: 'key-'.gmdate('YmdHis'), $signatureAlgorithm);
        $createdAt = ($key->createdAt ?? new \DateTimeImmutable())->getTimestamp();

        $this->repository->save(new SigningKeyRecord(
            $key->kid,
            $key->publicKeyPem,
            $key->privateKeyPem,
            $signatureAlgorithm->value,
            $signatureAlgorithm->keyType(),
            'sig',
            SigningKeyStatus::Active,
            $signatureAlgorithm->curve(),
            $createdAt,
        ), $salesChannelId);

        return [
            'kid' => $key->kid,
            'algorithm' => $signatureAlgorithm->value,
            'status' => SigningKeyStatus::Active->value,
            'createdAt' => self::isoDate($createdAt),
            'publicKey' => $this->signingKeyManager->toPublicKey($key)->toJwk(),
        ];
    }

    /**
     * Retires the key at once: from now on it is neither published nor used to sign.
     */
    public function retire(?string $salesChannelId, string $kid): bool
    {
        $existing = $this->repository->find($kid, $salesChannelId);
        if (null === $existing) {
            return false;
        }

        $this->repository->save(new SigningKeyRecord(
            $existing->kid,
            $existing->publicKeyPem,
            $existing->privateKeyPem,
            $existing->algorithm,
            $existing->keyType,
            $existing->use,
            SigningKeyStatus::Retired,
            $existing->curve,
            $existing->createdAt,
            time(),
        ), $salesChannelId);

        return true;
    }

    public function delete(?string $salesChannelId, string $kid): bool
    {
        return $this->repository->delete($kid, $salesChannelId);
    }

    /**
     * @return array<string, string>|null null for an algorithm the SDK does not know
     */
    private function publicJwk(SigningKeyRecord $key): ?array
    {
        $algorithm = SignatureAlgorithm::tryFrom($key->algorithm);
        if (null === $algorithm) {
            return null;
        }

        return $this->signingKeyManager->toPublicKey(new ManagedSigningKey(
            $key->kid,
            $algorithm,
            $key->publicKeyPem,
            $key->privateKeyPem,
            $key->status->value,
        ))->toJwk();
    }

    private static function isoDate(?int $timestamp): ?string
    {
        return null === $timestamp ? null : gmdate('c', $timestamp);
    }
}
