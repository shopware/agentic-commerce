<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessage;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessageHandler;
use Ucp\Sdk\Model\RequestContext;
use Ucp\Sdk\Model\Webhook\OrderWebhookPayload;
use Ucp\Sdk\Model\Webhook\WebhookDispatchResult;
use Ucp\Sdk\Service\OrderWebhookPublisherInterface;

/** @internal */
#[CoversClass(OrderWebhookMessageHandler::class)]
final class OrderWebhookMessageHandlerTest extends TestCase
{
    private const WEBHOOK_URL = 'https://agent.example/webhook';
    private const ORDER_ID = '99999999999999999999999999999999';
    private const SALES_CHANNEL_ID = '22222222222222222222222222222222';

    #[Test]
    public function testSendsTheQueuedWebhookForItsSalesChannelAndShopUrl(): void
    {
        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->expects(static::once())
            ->method('publish')
            ->with(
                self::WEBHOOK_URL,
                static::equalTo(new OrderWebhookPayload('order.created', self::ORDER_ID, ['order' => ['id' => self::ORDER_ID]])),
                static::callback(static fn (RequestContext $context): bool => 'shop.example' === $context->host
                    && 'https://shop.example' === $context->runtimeConfiguration?->baseUri
                    && self::SALES_CHANNEL_ID === $context->runtimeConfiguration->tenantIdentifier),
            )
            ->willReturn(new WebhookDispatchResult(self::WEBHOOK_URL, 200, true));

        (new OrderWebhookMessageHandler($publisher, $this->configService(new UcpConfig())))($this->message('order.created'));
    }

    #[Test]
    public function testAFailedDeliveryIsLoggedAndLeavesTheQueue(): void
    {
        $failure = new \RuntimeException('No signing key available for webhook dispatch.');
        $publisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $publisher->method('publish')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())
            ->method('error')
            ->with('Sending the order webhook failed.', [
                'event' => 'order.updated',
                'orderId' => self::ORDER_ID,
                'exception' => $failure,
            ]);

        (new OrderWebhookMessageHandler($publisher, $this->configService(new UcpConfig()), $logger))($this->message('order.updated'));
    }

    private function message(string $event): OrderWebhookMessage
    {
        return new OrderWebhookMessage(self::WEBHOOK_URL, $event, self::ORDER_ID, ['order' => ['id' => self::ORDER_ID]], self::SALES_CHANNEL_ID, 'https://shop.example');
    }

    private function configService(UcpConfig $config): UcpConfigService
    {
        $repository = $this->createMock(UcpConfigRepositoryInterface::class);
        $repository->method('find')->willReturn($config);

        return new UcpConfigService($repository, $this->createMock(LegacyConfigStoreInterface::class));
    }
}
