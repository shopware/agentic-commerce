<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Order;

use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryStates;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\Event\OrderStateMachineStateChangeEvent;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Sends the order again on every change of its state, its payment or its deliveries, because the business
 * "MUST send full order entity on updates" (`shopping/order/index.md` "Events", Guidelines).
 *
 * @internal
 */
#[Package('after-sales')]
final class OrderStateSubscriber implements EventSubscriberInterface
{
    /** @var list<string> */
    private const ORDER_STATES = [
        OrderStates::STATE_OPEN,
        OrderStates::STATE_IN_PROGRESS,
        OrderStates::STATE_COMPLETED,
        OrderStates::STATE_CANCELLED,
    ];

    /**
     * The checkout status of a placed order is read from its newest transaction, so a payment
     * transition changes what `checkout.get` answers and the platform has to hear about it.
     *
     * @var list<string>
     */
    private const TRANSACTION_STATES = [
        OrderTransactionStates::STATE_OPEN,
        OrderTransactionStates::STATE_IN_PROGRESS,
        OrderTransactionStates::STATE_UNCONFIRMED,
        OrderTransactionStates::STATE_REMINDED,
        OrderTransactionStates::STATE_AUTHORIZED,
        OrderTransactionStates::STATE_PAID,
        OrderTransactionStates::STATE_PARTIALLY_PAID,
        OrderTransactionStates::STATE_REFUNDED,
        OrderTransactionStates::STATE_PARTIALLY_REFUNDED,
        OrderTransactionStates::STATE_CANCELLED,
        OrderTransactionStates::STATE_CHARGEBACK,
        OrderTransactionStates::STATE_FAILED,
    ];

    /**
     * A delivery transition changes the order's fulfillment: its expectations, the fulfilled
     * quantities of its lines and its `shipped` events.
     *
     * @var list<string>
     */
    private const DELIVERY_STATES = [
        OrderDeliveryStates::STATE_OPEN,
        OrderDeliveryStates::STATE_PARTIALLY_SHIPPED,
        OrderDeliveryStates::STATE_SHIPPED,
        OrderDeliveryStates::STATE_RETURNED,
        OrderDeliveryStates::STATE_PARTIALLY_RETURNED,
        OrderDeliveryStates::STATE_CANCELLED,
    ];

    public function __construct(
        private readonly OrderWebhookEmitter $webhookEmitter,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        $events = [];
        foreach (self::ORDER_STATES as $state) {
            $events['state_enter.'.OrderStates::STATE_MACHINE.'.'.$state] = 'onOrderStateChanged';
        }

        // Core dispatches a payment transition as the same event class, carrying the order.
        foreach (self::TRANSACTION_STATES as $state) {
            $events['state_enter.'.OrderTransactionStates::STATE_MACHINE.'.'.$state] = 'onOrderStateChanged';
        }

        // Core dispatches a delivery transition as a subclass of that event, carrying the order.
        foreach (self::DELIVERY_STATES as $state) {
            $events['state_enter.'.OrderDeliveryStates::STATE_MACHINE.'.'.$state] = 'onOrderStateChanged';
        }

        return $events;
    }

    public function onOrderStateChanged(OrderStateMachineStateChangeEvent $event): void
    {
        $order = $event->getOrder();

        $this->webhookEmitter->emit($order->getId(), $order->getSalesChannelId());
    }
}
