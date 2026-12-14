<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Setup;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Swag\AgenticCommerce\System\SalesChannel\SalesChannelTypeClassification;
use Swag\AgenticCommerce\Tests\Unit\System\SalesChannel\Fixtures\StaticSalesChannelTypeResolver;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupChannelLoader;

/**
 * A loader over in-memory sales channels, shaped like the partial entities the DAL returns.
 *
 * @internal
 */
trait BuildsSetupChannelLoader
{
    /**
     * @param list<array{id: string, name: string, active?: bool, maintenance?: bool, domains?: list<string>, type?: SalesChannelTypeClassification}> $channels
     */
    private function setupChannelLoader(array $channels): UcpSetupChannelLoader
    {
        $entities = [];
        $classes = [];
        foreach ($channels as $channel) {
            $domains = array_map(static function (string $url): PartialEntity {
                $domain = new PartialEntity();
                $domain->assign(['id' => md5($url), 'url' => $url]);

                return $domain;
            }, $channel['domains'] ?? ['https://shop.example']);

            $entity = new PartialEntity();
            $entity->assign([
                'id' => $channel['id'],
                'name' => $channel['name'],
                'active' => $channel['active'] ?? true,
                'maintenance' => $channel['maintenance'] ?? false,
                'domains' => new EntityCollection($domains),
            ]);
            $entities[$channel['id']] = $entity;
            $classes[$channel['id']] = $channel['type'] ?? SalesChannelTypeClassification::Storefront;
        }

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(function (Criteria $criteria) use ($entities): EntitySearchResult {
            $ids = $criteria->getIds();
            $matching = [] === $ids ? $entities : array_intersect_key($entities, array_flip(array_filter($ids, \is_string(...))));
            $result = $this->createMock(EntitySearchResult::class);
            $result->method('getEntities')->willReturn(new EntityCollection(array_values($matching)));

            return $result;
        });
        $repository->method('searchIds')->willReturnCallback(function (Criteria $criteria) use ($entities): IdSearchResult {
            $result = $this->createMock(IdSearchResult::class);
            $result->method('getIds')->willReturn(array_values(array_intersect(array_filter($criteria->getIds(), \is_string(...)), array_keys($entities))));

            return $result;
        });

        return new UcpSetupChannelLoader($repository, new StaticSalesChannelTypeResolver(SalesChannelTypeClassification::Other, $classes));
    }
}
