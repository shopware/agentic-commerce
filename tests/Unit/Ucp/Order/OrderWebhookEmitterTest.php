<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Order;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Swag\AgenticCommerce\System\SalesChannel\AbstractSalesChannelTypeResolver;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookEmitter;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookMessage;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[CoversClass(OrderWebhookEmitter::class)]
final class OrderWebhookEmitterTest extends TestCase
{
    private const ORDER_ID = 'order-1';
    private const SALES_CHANNEL_ID = 'sales-channel-1';

    private ?string $checkoutId = 'checkout-1';

    private ?OrderPlatform $platform = null;

    private ?string $webhookUrlOverride = null;

    /** @var list<object> */
    private array $queued = [];

    private CheckoutCompletionStoreInterface&MockObject $completionStore;

    protected function setUp(): void
    {
        $this->completionStore = $this->createMock(CheckoutCompletionStoreInterface::class);
        $this->completionStore->method('completedCheckoutId')->willReturnCallback(fn (): ?string => $this->checkoutId);
        $this->completionStore->method('orderPlatform')->willReturnCallback(fn (): ?OrderPlatform => $this->platform);
    }

    #[Test]
    public function testTheWebhookIsQueuedForTheUrlThePlatformPublishedUnderTheProfileItPlacedTheOrderWith(): void
    {
        $this->platform = new OrderPlatform('scope', 'https://platform.test/webhooks', 'https://shop.test/en');
        $this->webhookUrlOverride = 'https://override.test/webhooks';

        $this->emitter()->emit(self::ORDER_ID, self::SALES_CHANNEL_ID);

        self::assertEquals([new OrderWebhookMessage(self::ORDER_ID, self::SALES_CHANNEL_ID, 'https://platform.test/webhooks', 'https://shop.test/en')], $this->queued);
    }

    #[Test]
    public function testThePlatformThatPublishedNoUrlGetsTheWebhookAtTheOverride(): void
    {
        $this->platform = new OrderPlatform('scope', null, 'https://shop.test/en');
        $this->webhookUrlOverride = 'https://override.test/webhooks';

        $this->emitter()->emit(self::ORDER_ID, self::SALES_CHANNEL_ID);

        self::assertEquals([new OrderWebhookMessage(self::ORDER_ID, self::SALES_CHANNEL_ID, 'https://override.test/webhooks', 'https://shop.test/en')], $this->queued);
    }

    #[Test]
    public function testACompletionRecordedBeforeThePlatformWasAddressesTheOrderWithTheFirstDomainOfTheChannel(): void
    {
        $this->webhookUrlOverride = 'https://override.test/webhooks';

        $this->emitter('https://shop.test/de')->emit(self::ORDER_ID, self::SALES_CHANNEL_ID);

        self::assertEquals([new OrderWebhookMessage(self::ORDER_ID, self::SALES_CHANNEL_ID, 'https://override.test/webhooks', 'https://shop.test/de')], $this->queued);
    }

    #[Test]
    public function testNoWebhookIsQueuedWithoutATarget(): void
    {
        $this->platform = new OrderPlatform('scope', null, 'https://shop.test/en');

        $this->emitter()->emit(self::ORDER_ID, self::SALES_CHANNEL_ID);

        self::assertSame([], $this->queued);
    }

    #[Test]
    public function testAnOrderNoUcpCheckoutPlacedSendsNoWebhook(): void
    {
        $this->checkoutId = null;
        $this->webhookUrlOverride = 'https://override.test/webhooks';

        $this->emitter()->emit(self::ORDER_ID, self::SALES_CHANNEL_ID);

        self::assertSame([], $this->queued);
    }

    private function emitter(?string $firstDomainUrl = null): OrderWebhookEmitter
    {
        $config = UcpConfig::fromArray(['agentAllowlist' => ['override.test'], 'webhookUrlOverride' => $this->webhookUrlOverride]);
        $configRepository = $this->createMock(UcpConfigRepositoryInterface::class);
        $configRepository->method('find')->willReturn($config);

        $domain = new SalesChannelDomainEntity();
        $domain->setId('domain-1');
        $domain->setUrl((string) $firstDomainUrl);
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(self::SALES_CHANNEL_ID);
        $salesChannel->setDomains(new SalesChannelDomainCollection(null === $firstDomainUrl ? [] : [$domain]));
        $salesChannelRepository = $this->createMock(EntityRepository::class);
        $salesChannelRepository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult('sales_channel', 1, new SalesChannelCollection([$salesChannel]), null, $criteria, $context),
        );
        $views = new SalesChannelViewProvider($salesChannelRepository, $this->createMock(AbstractSalesChannelTypeResolver::class));

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->queued[] = $message;

            return new Envelope($message);
        });

        return new OrderWebhookEmitter(
            $this->completionStore,
            new UcpConfigService($configRepository, $this->createMock(LegacyConfigStoreInterface::class)),
            $views,
            $messageBus,
        );
    }
}
