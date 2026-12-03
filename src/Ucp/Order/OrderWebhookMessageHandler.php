<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Order;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Ucp\Sdk\Model\RequestContext;
use Ucp\Sdk\Model\Webhook\OrderWebhookPayload;
use Ucp\Sdk\Service\OrderWebhookPublisherInterface;

/**
 * Sends a queued order webhook. No UCP request exists in a worker, so the request context is
 * rebuilt from the sales channel's runtime configuration.
 *
 * @internal
 */
#[AsMessageHandler]
#[Package('after-sales')]
final class OrderWebhookMessageHandler
{
    public function __construct(
        private readonly OrderWebhookPublisherInterface $publisher,
        private readonly UcpConfigService $configService,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(OrderWebhookMessage $message): void
    {
        try {
            $runtimeConfiguration = $this->configService->getConfig($message->salesChannelId)
                ->toRuntimeConfiguration($message->baseUri, $message->salesChannelId);

            $this->publisher->publish(
                $message->targetUrl,
                new OrderWebhookPayload($message->event, $message->orderId, $message->payload),
                new RequestContext(
                    parse_url($runtimeConfiguration->baseUri, \PHP_URL_HOST) ?: '',
                    runtimeConfiguration: $runtimeConfiguration,
                ),
            );
        } catch (\Throwable $exception) {
            // Not thrown on: the queue would send the webhook again after the SDK's own attempts.
            $this->logger?->error('Sending the order webhook failed.', [
                'event' => $message->event,
                'orderId' => $message->orderId,
                'exception' => $exception,
            ]);
        }
    }
}
