<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Order;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Queues the webhook of an order a UCP checkout placed: a delivery waits up to ten seconds per
 * attempt, and the agent's `checkout.complete` is one of the callers.
 *
 * The target is the `webhook_url` the platform published for the order capability when it completed
 * the checkout (`shopping/order/index.md` "Webhook URL Configuration"). The sales channel's webhook
 * URL override is the target only for a platform that published none.
 *
 * @internal
 */
#[Package('after-sales')]
final class OrderWebhookEmitter
{
    public function __construct(
        private readonly CheckoutCompletionStoreInterface $completionStore,
        private readonly UcpConfigService $configService,
        private readonly SalesChannelViewProvider $salesChannelViewProvider,
        private readonly MessageBusInterface $messageBus,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function emit(string $orderId, string $salesChannelId): void
    {
        try {
            $this->queue($orderId, $salesChannelId);
        } catch (\Throwable $exception) {
            // The order placement or state change that caused the webhook must go on without it.
            $this->logger?->error('Order webhook not queued.', ['orderId' => $orderId, 'exception' => $exception]);
        }
    }

    private function queue(string $orderId, string $salesChannelId): void
    {
        if (null === $this->completionStore->completedCheckoutId($orderId)) {
            return;
        }

        $platform = $this->completionStore->orderPlatform($orderId);
        $targetUrl = $platform->webhookUrl ?? $this->configService->getConfig($salesChannelId)->webhookUrlOverride;
        if (null === $targetUrl) {
            return;
        }

        // A completion recorded before the platform was: the sales channel's own domain names the shop.
        $businessBaseUri = $platform->businessBaseUri ?? $this->salesChannelViewProvider->firstDomainUrl($salesChannelId);
        if (null === $businessBaseUri || '' === $businessBaseUri) {
            $this->logger?->warning('Order webhook not queued: the sales channel has no domain to address the order with.', ['orderId' => $orderId]);

            return;
        }

        $this->messageBus->dispatch(new OrderWebhookMessage($orderId, $salesChannelId, $targetUrl, $businessBaseUri));
    }
}
