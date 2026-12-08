<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Order;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigResolver;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderDeliveryHistory;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderGateway;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderMapper;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Ucp\Sdk\Service\OrderWebhookPublisherInterface;

/**
 * Sends a queued order webhook through the SDK, which signs it by REST request signing and sends the
 * order document itself (`shopping/order/index.md` "Order Event Webhook", "Webhook Signature
 * Verification").
 *
 * No UCP request exists in a worker, so the order is read through the repository: this is the
 * merchant side reacting to its own order, not a buyer-facing read (decisions log, order slice).
 *
 * @internal
 */
#[AsMessageHandler]
#[Package('after-sales')]
final class OrderWebhookMessageHandler
{
    /**
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(
        private readonly EntityRepository $orderRepository,
        private readonly CheckoutCompletionStoreInterface $completionStore,
        private readonly UcpConfigService $configService,
        private readonly ShopwareRuntimeConfigResolver $runtimeConfigResolver,
        private readonly ShopwareOrderMapper $mapper,
        private readonly OrderPermalinkBuilder $permalinkBuilder,
        private readonly OrderWebhookPublisherInterface $publisher,
        private readonly ShopwareOrderDeliveryHistory $deliveryHistory,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(OrderWebhookMessage $message): void
    {
        try {
            $this->send($message);
        } catch (\Throwable $exception) {
            // Not thrown on: the queue would send the webhook again after the SDK's own retries.
            $this->logger?->error('Sending the order webhook failed.', ['orderId' => $message->orderId, 'exception' => $exception]);
        }
    }

    private function send(OrderWebhookMessage $message): void
    {
        $checkoutId = $this->completionStore->completedCheckoutId($message->orderId);
        $context = Context::createDefaultContext();
        $order = $this->orderRepository->search(
            (new Criteria([$message->orderId]))->addAssociations(ShopwareOrderGateway::ORDER_ASSOCIATIONS),
            $context,
        )->getEntities()->first();

        if (null === $checkoutId || !$order instanceof OrderEntity) {
            return;
        }

        $config = $this->runtimeConfigResolver->forChannel($this->configService->getConfig($message->salesChannelId), $message->salesChannelId, $message->businessBaseUri);
        if (null === $config) {
            $this->logger?->warning('Order webhook not sent: the sales channel serves no UCP anymore.', ['orderId' => $message->orderId]);

            return;
        }

        $currency = $order->getCurrency()?->getIsoCode()
            ?? throw new \LogicException(\sprintf('Order "%s" was loaded without its currency.', $message->orderId));

        $result = $this->publisher->publish(
            $this->mapper->toOrder(
                $order,
                $checkoutId,
                $this->permalinkBuilder->buildForBaseUri($order, $config->protocol->baseUri),
                $currency,
                $this->deliveryHistory->shippedAt($order, $context),
            ),
            $message->targetUrl,
            $config,
        );

        if (!$result->delivered) {
            $this->logger?->warning('The order webhook was not delivered.', [
                'orderId' => $message->orderId,
                'attempts' => $result->attempts,
                'status' => $result->statusCode,
                'failure' => $result->failure,
            ]);
        }
    }
}
