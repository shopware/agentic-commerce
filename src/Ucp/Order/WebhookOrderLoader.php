<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Order;

use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareDataMapper;

/**
 * Loads an order with the associations a UCP order view reads. The events that carry an order load
 * their own set: neither includes the billing address the buyer's phone number sits on, so a
 * webhook built from the event's order would omit data the same order returns through `order.get`.
 *
 * @internal
 */
#[Package('after-sales')]
final class WebhookOrderLoader
{
    /**
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(
        private readonly EntityRepository $orderRepository,
    ) {
    }

    /**
     * The order as the webhook should state it, or the one that was handed in when it cannot be
     * read back: a webhook with a thinner payload still beats none.
     */
    public function load(OrderEntity $order, Context $context): OrderEntity
    {
        $criteria = (new Criteria([$order->getId()]))->addAssociations(ShopwareDataMapper::ORDER_ASSOCIATIONS);

        return $this->orderRepository->search($criteria, $context)->getEntities()->first() ?? $order;
    }
}
