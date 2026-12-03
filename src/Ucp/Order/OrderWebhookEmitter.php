<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Order;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutWebhookUrlGuard;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareDataMapperInterface;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\Messenger\MessageBusInterface;
use Ucp\Sdk\Exception\ValidationException;
use Ucp\Sdk\Model\RequestContext;

/**
 * Queues the order webhooks of a UCP checkout: a delivery waits up to ten seconds per attempt, and
 * the buyer's order request is one of the callers. Outside the UCP request cycle no request context
 * exists; it is then rebuilt from the sales channel's runtime configuration.
 *
 * @internal
 */
#[Package('after-sales')]
final class OrderWebhookEmitter
{
    public function __construct(
        private readonly UcpConfigService $configService,
        private readonly CheckoutWebhookUrlGuard $webhookUrlGuard,
        private readonly SalesChannelViewProvider $salesChannelViewProvider,
        private readonly WebhookOrderLoader $orderLoader,
        private readonly OrderPermalinkBuilder $orderPermalinkBuilder,
        private readonly ShopwareDataMapperInterface $mapper,
        private readonly MessageBusInterface $messageBus,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param RequestContext|null $requestContext the UCP request that caused the webhook, when there is one
     */
    public function publish(string $event, OrderEntity $order, string $checkoutId, Context $context, ?RequestContext $requestContext = null): void
    {
        try {
            $this->queue($event, $order, $checkoutId, $context, $requestContext);
        } catch (\Throwable $exception) {
            // The order placement or the payment that caused the webhook must go on without it.
            $this->logger?->error('Order webhook not sent: it could not be built.', [
                'event' => $event,
                'orderId' => $order->getId(),
                'exception' => $exception,
            ]);
        }
    }

    private function queue(string $event, OrderEntity $order, string $checkoutId, Context $context, ?RequestContext $requestContext): void
    {
        $salesChannelId = $order->getSalesChannelId();
        $config = $this->configService->getConfig($salesChannelId);
        if (null === $config->webhookUrlOverride) {
            return;
        }

        try {
            $this->webhookUrlGuard->assertAllowed($config->webhookUrlOverride, $config, $salesChannelId);
        } catch (ValidationException $exception) {
            $this->logger?->warning('Order webhook not sent: the webhook URL is not permitted.', [
                'event' => $event,
                'orderId' => $order->getId(),
                'reason' => $exception->getMessage(),
            ]);

            return;
        }

        $requestContext ??= $this->requestContext($config, $salesChannelId, $context);
        if (null === $requestContext) {
            $this->logger?->warning('Order webhook not sent: the sales channel has no domain to address the order with.', [
                'event' => $event,
                'orderId' => $order->getId(),
            ]);

            return;
        }

        // The same order URL the completion and the read return: `permalink_url` means one
        // thing, and a continue URL is a checkout return address rather than an order page.
        $order = $this->orderLoader->load($order, $context);
        $permalinkUrl = $this->orderPermalinkBuilder->build($order, $requestContext);

        $this->messageBus->dispatch(new OrderWebhookMessage(
            $config->webhookUrlOverride,
            $event,
            $order->getId(),
            ['order' => $this->mapper->toOrderView($order, $permalinkUrl, $checkoutId)->toArray()],
            $salesChannelId,
            $requestContext->runtimeConfiguration?->baseUri ?? 'https://'.$requestContext->host,
        ));
    }

    private function requestContext(UcpConfig $config, string $salesChannelId, Context $context): ?RequestContext
    {
        // Outside a request nothing states the domain, so the sales channel answers for it. A
        // channel with a UCP profile domain keeps using that one.
        $fallbackBaseUri = $this->salesChannelViewProvider->firstDomainUrl($salesChannelId, $context) ?? '';
        $runtimeConfiguration = $config->toRuntimeConfiguration($fallbackBaseUri, $salesChannelId);
        $host = parse_url($runtimeConfiguration->baseUri, \PHP_URL_HOST) ?: '';

        return '' === $host ? null : new RequestContext($host, runtimeConfiguration: $runtimeConfiguration);
    }
}
