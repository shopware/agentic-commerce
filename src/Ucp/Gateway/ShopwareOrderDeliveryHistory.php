<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineHistory\StateMachineHistoryCollection;

/**
 * When each delivery of an order last entered `shipped`, the time of its `shipped` fulfillment
 * event (`shopping/order/index.md` "Fulfillment Events").
 *
 * The state machine history is the shop's own record of the transition and no store-api route
 * exposes it, so it is read through its repository: merchant-side metadata, not a buyer-facing
 * flow (decisions log, order slice).
 *
 * @internal
 */
#[Package('after-sales')]
final class ShopwareOrderDeliveryHistory
{
    /**
     * A delivery in one of these states may have shipped in full; no other state can have.
     */
    private const SHIPPED_STATES = [
        OrderDeliveryStates::STATE_SHIPPED,
        OrderDeliveryStates::STATE_RETURNED,
        OrderDeliveryStates::STATE_PARTIALLY_RETURNED,
    ];

    /**
     * @param EntityRepository<StateMachineHistoryCollection> $historyRepository
     */
    public function __construct(
        private readonly EntityRepository $historyRepository,
    ) {
    }

    /**
     * @return array<string, \DateTimeInterface> delivery id => time it last entered `shipped`
     */
    public function shippedAt(OrderEntity $order, Context $context): array
    {
        $deliveryIds = [];
        foreach ($order->getDeliveries() ?? [] as $delivery) {
            if (\in_array($delivery->getStateMachineState()?->getTechnicalName(), self::SHIPPED_STATES, true)) {
                $deliveryIds[] = $delivery->getId();
            }
        }

        if ([] === $deliveryIds) {
            return [];
        }

        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('entityName', OrderDeliveryDefinition::ENTITY_NAME))
            ->addFilter(new EqualsAnyFilter('referencedId', $deliveryIds))
            ->addFilter(new EqualsFilter('toStateMachineState.technicalName', OrderDeliveryStates::STATE_SHIPPED))
            ->addSorting(new FieldSorting('createdAt', FieldSorting::ASCENDING));

        $shippedAt = [];
        foreach ($this->historyRepository->search($criteria, $context)->getEntities() as $entry) {
            $createdAt = $entry->getCreatedAt();
            if (null !== $createdAt) {
                // Sorted oldest first, so the last entry per delivery wins.
                $shippedAt[$entry->getReferencedId()] = $createdAt;
            }
        }

        return $shippedAt;
    }
}
