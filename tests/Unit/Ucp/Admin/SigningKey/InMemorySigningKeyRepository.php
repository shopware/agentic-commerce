<?php

declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Admin\SigningKey;

use Ucp\Sdk\Repository\ManagedSigningKeyRepositoryInterface;
use Ucp\Sdk\Repository\Record\SigningKeyRecord;

/**
 * Keeps signing keys per tenant in memory, so a test can read back what was stored where.
 *
 * @internal
 */
final class InMemorySigningKeyRepository implements ManagedSigningKeyRepositoryInterface
{
    /** @var array<string, array<string, SigningKeyRecord>> */
    private array $keys = [];

    public function save(SigningKeyRecord $key, ?string $tenantId = null): void
    {
        $this->keys[$tenantId ?? ''][$key->kid] = $key;
        ksort($this->keys[$tenantId ?? ''], \SORT_STRING);
    }

    public function find(string $kid, ?string $tenantId = null): ?SigningKeyRecord
    {
        return $this->keys[$tenantId ?? ''][$kid] ?? null;
    }

    public function delete(string $kid, ?string $tenantId = null): bool
    {
        if (!isset($this->keys[$tenantId ?? ''][$kid])) {
            return false;
        }

        unset($this->keys[$tenantId ?? ''][$kid]);

        return true;
    }

    public function all(?string $tenantId = null): array
    {
        return array_values($this->keys[$tenantId ?? ''] ?? []);
    }

    public function active(?string $tenantId = null): array
    {
        return array_values(array_filter(
            $this->all($tenantId),
            static fn (SigningKeyRecord $key): bool => $key->status->isPublished(),
        ));
    }

    public function purgeRetired(int $olderThanUnixTimestamp): void
    {
    }
}
