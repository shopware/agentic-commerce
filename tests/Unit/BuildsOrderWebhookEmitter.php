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
use Swag\AgenticCommerce\Ucp\Order\DeferredOrderWebhookPublisher;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookEmitter;
use Swag\AgenticCommerce\Ucp\Order\WebhookOrderLoader;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Service\OrderWebhookPublisherInterface;

/**
 * Builds the emitter outside an HTTP request, where it sends at once, for an order that cannot be read back.
 *
 * @phpstan-require-extends TestCase
 *
 * @internal
 */
trait BuildsOrderWebhookEmitter
{
    private function orderWebhookEmitter(UcpConfigService $configService, ?OrderWebhookPublisherInterface $publisher = null): OrderWebhookEmitter
    {
        $salesChannelViewProvider = new SalesChannelViewProvider($this->createMock(EntityRepository::class), new StaticSalesChannelTypeResolver());
        $orderRepository = $this->createMock(EntityRepository::class);
        $publisher ??= $this->createMock(OrderWebhookPublisherInterface::class);
        $orderRepository->method('search')->willReturn(new EntitySearchResult('order', 0, new OrderCollection(), null, new Criteria(), Context::createDefaultContext()));

        return new OrderWebhookEmitter(
            $configService,
            new CheckoutWebhookUrlGuard($salesChannelViewProvider),
            $salesChannelViewProvider,
            new WebhookOrderLoader($orderRepository),
            new OrderPermalinkBuilder(),
            new ShopwareDataMapper(),
            new DeferredOrderWebhookPublisher(static fn () => $publisher, new RequestStack()),
        );
    }
}
