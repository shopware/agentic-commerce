<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Setup;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Swag\AgenticCommerce\System\SalesChannel\AbstractSalesChannelTypeResolver;
use Swag\AgenticCommerce\System\SalesChannel\SalesChannelTypeClassification;

/**
 * Storefront sales channels only: the wizard prepares what shoppers browse, headless channels stay manual.
 *
 * @internal
 */
#[Package('framework')]
final class UcpSetupChannelLoader
{
    /**
     * @param EntityRepository<SalesChannelCollection> $salesChannelRepository
     */
    public function __construct(
        private readonly EntityRepository $salesChannelRepository,
        private readonly AbstractSalesChannelTypeResolver $salesChannelTypeResolver,
    ) {
    }

    /**
     * @param list<string>|null $salesChannelIds null loads every sales channel
     *
     * @return array<string, UcpSetupChannel> keyed by id, ordered by name
     */
    public function storefrontChannels(Context $context, ?array $salesChannelIds = null): array
    {
        if ([] === $salesChannelIds) {
            return [];
        }

        $criteria = new Criteria($salesChannelIds);
        $criteria->addFields(['name', 'active', 'maintenance', 'domains.url']);

        $entities = $this->salesChannelRepository->search($criteria, $context)->getEntities();
        $ids = [];
        foreach ($entities as $entity) {
            $ids[] = $entity->getUniqueIdentifier();
        }
        $classifications = $this->salesChannelTypeResolver->resolveMany($ids);

        $channels = [];
        foreach ($entities as $entity) {
            $id = $entity->getUniqueIdentifier();
            if (SalesChannelTypeClassification::Storefront !== ($classifications[$id] ?? null)) {
                continue;
            }

            $channels[$id] = $this->channel($id, $entity);
        }

        uasort($channels, static fn (UcpSetupChannel $a, UcpSetupChannel $b): int => strnatcasecmp($a->name, $b->name));

        return $channels;
    }

    /**
     * @param list<string> $salesChannelIds
     *
     * @return list<string>
     */
    public function existingIds(array $salesChannelIds, Context $context): array
    {
        if ([] === $salesChannelIds) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->salesChannelRepository->searchIds(new Criteria($salesChannelIds), $context)->getIds();

        return $ids;
    }

    private function channel(string $id, Entity $entity): UcpSetupChannel
    {
        $domains = [];
        foreach ($entity->get('domains') ?? [] as $domain) {
            $url = $domain instanceof Entity ? $domain->get('url') : null;
            if (\is_string($url)) {
                $domains[] = ['url' => $url];
            }
        }

        $name = $entity->getTranslation('name') ?? $entity->get('name');

        return new UcpSetupChannel(
            $id,
            \is_string($name) ? $name : '',
            true === $entity->get('active'),
            true === $entity->get('maintenance'),
            $domains,
        );
    }
}
