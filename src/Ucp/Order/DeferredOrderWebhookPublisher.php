<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Order;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\KernelEvents;
use Ucp\Sdk\Model\RequestContext;
use Ucp\Sdk\Model\Webhook\OrderWebhookPayload;
use Ucp\Sdk\Service\OrderWebhookPublisherInterface;

/**
 * Sends order webhooks after the response of the request that caused them. A delivery waits up to
 * ten seconds per attempt and is retried, and the buyer's order request is one of those requests.
 * Outside an HTTP request nobody waits for a response, so the webhook goes out at once.
 *
 * @internal
 */
#[Package('after-sales')]
final class DeferredOrderWebhookPublisher implements EventSubscriberInterface
{
    /** @var list<array{0: string, 1: OrderWebhookPayload, 2: RequestContext}> */
    private array $pending = [];

    /**
     * @param \Closure(): OrderWebhookPublisherInterface $publisher lazy, as this listener is built on every request
     */
    public function __construct(
        private readonly \Closure $publisher,
        private readonly RequestStack $requestStack,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => 'flush'];
    }

    public function publish(string $targetUrl, OrderWebhookPayload $payload, RequestContext $context): void
    {
        $this->pending[] = [$targetUrl, $payload, $context];

        if (null === $this->requestStack->getMainRequest()) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        // First in, first out: `order.created` has to reach the agent before `order.updated`.
        while (null !== $delivery = array_shift($this->pending)) {
            [$targetUrl, $payload, $context] = $delivery;

            try {
                ($this->publisher)()->publish($targetUrl, $payload, $context);
            } catch (\Throwable $exception) {
                $this->logger?->error('Sending the order webhook failed.', [
                    'event' => $payload->event,
                    'orderId' => $payload->orderId,
                    'exception' => $exception,
                ]);
            }
        }
    }
}
