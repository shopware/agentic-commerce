<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Swag\AgenticCommerce\Ucp\Order\DeferredOrderWebhookPublisher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\KernelEvents;
use Ucp\Sdk\Model\RequestContext;
use Ucp\Sdk\Model\Webhook\OrderWebhookPayload;
use Ucp\Sdk\Model\Webhook\WebhookDispatchResult;
use Ucp\Sdk\Service\OrderWebhookPublisherInterface;

/** @internal */
#[CoversClass(DeferredOrderWebhookPublisher::class)]
final class DeferredOrderWebhookPublisherTest extends TestCase
{
    private const WEBHOOK_URL = 'https://agent.example/webhook';
    private const ORDER_ID = '99999999999999999999999999999999';

    #[Test]
    public function testFlushesWhenTheKernelTerminates(): void
    {
        self::assertSame([KernelEvents::TERMINATE => 'flush'], DeferredOrderWebhookPublisher::getSubscribedEvents());
    }

    #[Test]
    public function testDuringARequestNothingIsSentBeforeTheKernelTerminates(): void
    {
        $sdkPublisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $sdkPublisher->expects(static::never())->method('publish');

        $publisher = new DeferredOrderWebhookPublisher(static fn () => $sdkPublisher, $this->requestStackInsideARequest());

        $publisher->publish(self::WEBHOOK_URL, $this->payload('order.created'), new RequestContext('shop.example'));
    }

    #[Test]
    public function testARequestWithoutAWebhookDoesNotBuildTheSdkPublisher(): void
    {
        $publisher = new DeferredOrderWebhookPublisher(
            static fn () => throw new \LogicException('The SDK publisher must stay unbuilt.'),
            $this->requestStackInsideARequest(),
        );

        $publisher->flush();

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function testTerminatingTheKernelSendsTheWebhooksInTheOrderTheyWereQueued(): void
    {
        $sentEvents = [];
        $requestContext = new RequestContext('shop.example');
        $sdkPublisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $sdkPublisher->expects(static::exactly(2))
            ->method('publish')
            ->with(self::WEBHOOK_URL, static::isInstanceOf(OrderWebhookPayload::class), $requestContext)
            ->willReturnCallback(static function (string $targetUrl, OrderWebhookPayload $payload) use (&$sentEvents): WebhookDispatchResult {
                $sentEvents[] = $payload->event;

                return new WebhookDispatchResult($targetUrl, 200, true);
            });

        $publisher = new DeferredOrderWebhookPublisher(static fn () => $sdkPublisher, $this->requestStackInsideARequest());
        $publisher->publish(self::WEBHOOK_URL, $this->payload('order.created'), $requestContext);
        $publisher->publish(self::WEBHOOK_URL, $this->payload('order.updated'), $requestContext);

        $publisher->flush();
        $publisher->flush();

        self::assertSame(['order.created', 'order.updated'], $sentEvents);
    }

    #[Test]
    public function testOutsideARequestTheWebhookIsSentAtOnce(): void
    {
        $payload = $this->payload('order.updated');
        $requestContext = new RequestContext('shop.example');
        $sdkPublisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $sdkPublisher->expects(static::once())
            ->method('publish')
            ->with(self::WEBHOOK_URL, $payload, $requestContext)
            ->willReturn(new WebhookDispatchResult(self::WEBHOOK_URL, 200, true));

        $publisher = new DeferredOrderWebhookPublisher(static fn () => $sdkPublisher, new RequestStack());

        $publisher->publish(self::WEBHOOK_URL, $payload, $requestContext);
    }

    #[Test]
    public function testAFailedDeliveryIsLoggedAndTheNextWebhookIsStillSent(): void
    {
        $failure = new \RuntimeException('No signing key available for webhook dispatch.');
        $sentEvents = [];
        $sdkPublisher = $this->createMock(OrderWebhookPublisherInterface::class);
        $sdkPublisher->method('publish')->willReturnCallback(
            static function (string $targetUrl, OrderWebhookPayload $payload) use (&$sentEvents, $failure): WebhookDispatchResult {
                if ('order.created' === $payload->event) {
                    throw $failure;
                }
                $sentEvents[] = $payload->event;

                return new WebhookDispatchResult($targetUrl, 200, true);
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())
            ->method('error')
            ->with('Sending the order webhook failed.', [
                'event' => 'order.created',
                'orderId' => self::ORDER_ID,
                'exception' => $failure,
            ]);

        $publisher = new DeferredOrderWebhookPublisher(static fn () => $sdkPublisher, $this->requestStackInsideARequest(), $logger);
        $publisher->publish(self::WEBHOOK_URL, $this->payload('order.created'), new RequestContext('shop.example'));
        $publisher->publish(self::WEBHOOK_URL, $this->payload('order.updated'), new RequestContext('shop.example'));

        $publisher->flush();

        self::assertSame(['order.updated'], $sentEvents);
    }

    private function requestStackInsideARequest(): RequestStack
    {
        $requestStack = new RequestStack();
        $requestStack->push(new Request());

        return $requestStack;
    }

    private function payload(string $event): OrderWebhookPayload
    {
        return new OrderWebhookPayload(event: $event, orderId: self::ORDER_ID, payload: ['order' => ['id' => self::ORDER_ID]]);
    }
}
