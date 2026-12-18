<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\SalesChannel;

use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/** @internal */
#[Package('framework')]
final class SalesChannelDomainResolverCacheInvalidator implements EventSubscriberInterface
{
    public function __construct(
        private readonly TagAwareCacheInterface $cache,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'sales_channel_domain.written' => 'invalidate',
            'sales_channel_domain.deleted' => 'invalidate',
            // Deleting a sales channel deletes its UCP config, and with it its profile domain.
            'sales_channel.deleted' => 'invalidate',
            // For SalesChannelMaintenanceReader.
            'sales_channel.written' => 'invalidate',
        ];
    }

    public function invalidate(EntityWrittenEvent $event): void
    {
        $this->cache->invalidateTags([SalesChannelDomainResolver::CACHE_TAG]);
    }
}
