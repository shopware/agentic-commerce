<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineHistory\StateMachineHistoryCollection;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineHistory\StateMachineHistoryEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderDeliveryHistory;

/** @internal */
#[CoversClass(ShopwareOrderDeliveryHistory::class)]
final class ShopwareOrderDeliveryHistoryTest extends TestCase
{
    #[Test]
    public function testAnOrderWithoutAShippedDeliveryReadsNoHistory(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(static::never())->method('search');

        $shippedAt = (new ShopwareOrderDeliveryHistory($repository))->shippedAt(
            $this->order([$this->delivery('delivery-1', OrderDeliveryStates::STATE_OPEN), $this->delivery('delivery-2', OrderDeliveryStates::STATE_PARTIALLY_SHIPPED)]),
            Context::createDefaultContext(),
        );

        self::assertSame([], $shippedAt);
    }

    #[Test]
    public function testEachShippedOrReturnedDeliveryGetsTheTimeItLastEnteredShipped(): void
    {
        $searched = null;
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(static::once())->method('search')->willReturnCallback(
            static function (Criteria $criteria, Context $context) use (&$searched): EntitySearchResult {
                $searched = $criteria;
                $entries = new StateMachineHistoryCollection([
                    self::entry('history-1', 'delivery-1', '2026-12-01T08:00:00+00:00'),
                    self::entry('history-2', 'delivery-1', '2026-12-03T08:00:00+00:00'),
                    self::entry('history-3', 'delivery-3', '2026-12-02T08:00:00+00:00'),
                ]);

                return new EntitySearchResult('state_machine_history', 3, $entries, null, $criteria, $context);
            },
        );

        $shippedAt = (new ShopwareOrderDeliveryHistory($repository))->shippedAt(
            $this->order([
                $this->delivery('delivery-1', OrderDeliveryStates::STATE_SHIPPED),
                $this->delivery('delivery-2', OrderDeliveryStates::STATE_OPEN),
                $this->delivery('delivery-3', OrderDeliveryStates::STATE_RETURNED),
            ]),
            Context::createDefaultContext(),
        );

        self::assertSame(
            ['delivery-1' => '2026-12-03T08:00:00+00:00', 'delivery-3' => '2026-12-02T08:00:00+00:00'],
            array_map(static fn (\DateTimeInterface $time): string => $time->format(\DATE_ATOM), $shippedAt),
        );
        self::assertInstanceOf(Criteria::class, $searched);
        $filters = $searched->getFilters();
        self::assertEquals(new EqualsFilter('entityName', 'order_delivery'), $filters[0]);
        self::assertEquals(new EqualsAnyFilter('referencedId', ['delivery-1', 'delivery-3']), $filters[1]);
        self::assertEquals(new EqualsFilter('toStateMachineState.technicalName', 'shipped'), $filters[2]);
    }

    private static function entry(string $id, string $deliveryId, string $createdAt): StateMachineHistoryEntity
    {
        $entry = new StateMachineHistoryEntity();
        $entry->setId($id);
        $entry->setReferencedId($deliveryId);
        $entry->setCreatedAt(new \DateTimeImmutable($createdAt));

        return $entry;
    }

    /**
     * @param list<OrderDeliveryEntity> $deliveries
     */
    private function order(array $deliveries): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId('order-1');
        $order->setDeliveries(new OrderDeliveryCollection($deliveries));

        return $order;
    }

    private function delivery(string $id, string $state): OrderDeliveryEntity
    {
        $stateEntity = new StateMachineStateEntity();
        $stateEntity->setTechnicalName($state);
        $delivery = new OrderDeliveryEntity();
        $delivery->setId($id);
        $delivery->setStateMachineState($stateEntity);

        return $delivery;
    }
}
