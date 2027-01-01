<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Config;

use Shopware\Core\Framework\Log\Package;

/** @internal */
#[Package('framework')]
interface UcpConfigRepositoryInterface
{
    public function find(string $salesChannelId): ?UcpConfig;

    /**
     * @param list<string> $salesChannelIds
     *
     * @return array<string, UcpConfig>
     */
    public function findMany(array $salesChannelIds): array;

    public function save(string $salesChannelId, UcpConfig $config): void;

    /**
     * The profile domain of every sales channel that stores one, as stored.
     *
     * @return array<string, string> profile domain by sales channel id
     */
    public function profileDomains(): array;

    /**
     * @return list<string> every sales channel whose stored config is active, whatever its type
     */
    public function activeSalesChannelIds(): array;
}
