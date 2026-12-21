<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\SalesChannel;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * The maintenance flag and IP allowlist as core's request transformer sets them: the list as JSON.
 *
 * @phpstan-type Maintenance array{active: bool, ipAllowlist: string|null}
 *
 * @internal
 */
#[Package('framework')]
final class SalesChannelMaintenanceReader
{
    private const CACHE_KEY_PREFIX = 'swag-agentic-commerce.sales-channel-maintenance.';

    /**
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     */
    public function __construct(
        private readonly EntityRepository $salesChannelRepository,
        private readonly ?TagAwareCacheInterface $cache = null,
    ) {
    }

    /**
     * @return Maintenance
     */
    public function read(string $salesChannelId): array
    {
        if (null === $this->cache) {
            return $this->load($salesChannelId);
        }

        return $this->cache->get(self::CACHE_KEY_PREFIX.$salesChannelId, function (ItemInterface $item) use ($salesChannelId): array {
            $item->tag(SalesChannelDomainResolver::CACHE_TAG);

            return $this->load($salesChannelId);
        });
    }

    /**
     * @return Maintenance
     */
    private function load(string $salesChannelId): array
    {
        $salesChannel = $this->salesChannelRepository
            ->search(new Criteria([$salesChannelId]), Context::createDefaultContext())
            ->getEntities()
            ->first();
        if (null === $salesChannel) {
            return ['active' => false, 'ipAllowlist' => null];
        }

        // `maintenanceIpAllowlist` exists from 6.7.13 on and wins, as in core's domain loader.
        $values = $salesChannel->getVars();
        $ipAllowlist = $values['maintenanceIpAllowlist'] ?? $values['maintenanceIpWhitelist'] ?? null;

        return [
            'active' => $salesChannel->isMaintenance(),
            'ipAllowlist' => \is_array($ipAllowlist) ? json_encode(array_values($ipAllowlist), \JSON_THROW_ON_ERROR) : null,
        ];
    }
}
