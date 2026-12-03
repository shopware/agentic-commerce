<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Swag\AgenticCommerce\Tests\Unit\System\SalesChannel\Fixtures\StaticSalesChannelTypeResolver;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutWebhookUrlGuard;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareDataMapper;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookEmitter;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessage;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessageHandler;
use Swag\AgenticCommerce\Ucp\Order\WebhookOrderLoader;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Ucp\Sdk\Service\OrderWebhookPublisherInterface;

/**
 * @phpstan-require-extends TestCase
 *
 * @internal
 */
trait BuildsOrderWebhookEmitter
{
    /**
     * An emitter for an order that cannot be read back.
     */
    private function orderWebhookEmitter(UcpConfigService $configService, ?OrderWebhookPublisherInterface $publisher = null): OrderWebhookEmitter
    {
        $salesChannelViewProvider = new SalesChannelViewProvider($this->createMock(EntityRepository::class), new StaticSalesChannelTypeResolver());
        $orderRepository = $this->createMock(EntityRepository::class);
        $orderRepository->method('search')->willReturn(new EntitySearchResult('order', 0, new OrderCollection(), null, new Criteria(), Context::createDefaultContext()));

        return new OrderWebhookEmitter(
            $configService,
            new CheckoutWebhookUrlGuard($salesChannelViewProvider),
            $salesChannelViewProvider,
            new WebhookOrderLoader($orderRepository),
            new OrderPermalinkBuilder(),
            new ShopwareDataMapper(),
            $this->messageBusSendingAtOnce($configService, $publisher ?? $this->createMock(OrderWebhookPublisherInterface::class)),
        );
    }

    /**
     * A bus that hands a queued webhook to its handler at once, where a shop leaves it to a worker.
     */
    private function messageBusSendingAtOnce(UcpConfigService $configService, OrderWebhookPublisherInterface $publisher): MessageBusInterface
    {
        return new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            OrderWebhookMessage::class => [new OrderWebhookMessageHandler($publisher, $configService)],
        ]))]);
    }
}
