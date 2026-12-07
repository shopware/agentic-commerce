<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Checkout;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentException;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentProcessor;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentResult;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\PaymentFailedMessage;
use Swag\AgenticCommerce\Ucp\Customer\GuestCustomerContextProvisionerInterface;
use Swag\AgenticCommerce\Ucp\Gateway\OrderGatewayInterface;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCheckoutMapper;
use Swag\AgenticCommerce\Ucp\Order\OrderPlacedSubscriber;
use Swag\AgenticCommerce\Ucp\Order\OrderPlatform;
use Swag\AgenticCommerce\Ucp\Order\OrderWebhookEmitter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Ucp\Sdk\Domain\Checkout\Checkout;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Checkout\PaymentInstrument;
use Ucp\Sdk\Domain\Common\Buyer;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Error\BusinessOutcomeException;
use Ucp\Sdk\Error\ProtocolErrorCode;
use Ucp\Sdk\Error\UcpProtocolException;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * Places the order of a checkout and runs its payment, under a lock per checkout, so that parallel
 * completions of one checkout place one order.
 *
 * Shopware registers the buyer as a guest first, which rotates the context token and moves the
 * cart with it. Everything written from then on is written under both the new token and the
 * checkout id, because the id is the only thing the agent holds.
 *
 * @internal
 */
#[Package('checkout')]
final class CheckoutCompleter
{
    /**
     * Set on the order's context while this class places it, so that {@see OrderPlacedSubscriber}
     * leaves an agent completion to this class.
     */
    public const AGENT_COMPLETION_STATE = 'swag-agentic-commerce-agent-completion';

    public const LOCK_KEY_PREFIX = 'ucp.checkout.completion.';

    public function __construct(
        private readonly OrderGatewayInterface $orderGateway,
        private readonly ShopwareCheckoutMapper $mapper,
        private readonly GuestCustomerContextProvisionerInterface $guestCustomerContextProvisioner,
        private readonly CheckoutSessionStore $sessionStore,
        private readonly CheckoutCompletionStoreInterface $completionStore,
        private readonly LockFactory $lockFactory,
        private readonly CheckoutContinueUrlBuilderInterface $continueUrlBuilder,
        private readonly OrderPermalinkBuilder $orderPermalinkBuilder,
        private readonly CompletionPaymentProcessor $completionPayment,
        private readonly CheckoutLegalLinkBuilder $legalLinkBuilder,
        private readonly OrderWebhookEmitter $webhookEmitter,
    ) {
    }

    /**
     * @param array<string, mixed> $metadata the checkout session as stored
     *
     * @return Checkout|null null when another request has completed this checkout; the caller replays it from the session
     *
     * @throws UcpProtocolException when another completion of this checkout is still running, or the checkout has no buyer
     */
    public function complete(
        string $checkoutId,
        array $metadata,
        Cart $cart,
        SalesChannelContext $salesChannelContext,
        RequestContext $requestContext,
        CheckoutStatus $statusBeforeCompletion,
        ?PaymentInstrument $paymentInstrument = null,
    ): ?Checkout {
        $salesChannelId = $salesChannelContext->getSalesChannelId();

        if (null !== $this->completionStore->completedOrderId($checkoutId)) {
            return null;
        }

        $lock = $this->lock($checkoutId, $salesChannelId);

        try {
            if (null !== $this->completionStore->completedOrderId($checkoutId)) {
                return null;
            }

            $buyer = $this->sessionStore->buyer($metadata);

            $customerContext = $this->guestCustomerContextProvisioner->ensureGuestCustomer(
                $salesChannelContext,
                $buyer,
                $this->sessionStore->guestAddress($metadata),
                $this->sessionStore->guestShippingAddress($metadata),
            );

            // Guest registration rotates the Shopware context token and migrates the persisted cart
            // along with it, so the token on the cart we were handed points at a storage entry that
            // no longer exists. Re-tokenize before ordering: the order route recalculates the cart
            // against the customer context anyway, but it rejects carts whose token it cannot find.
            $cart->setToken($customerContext->getToken());

            try {
                try {
                    $customerContext = $this->completionPayment->apply(
                        $paymentInstrument,
                        $customerContext,
                        $requestContext,
                    );
                } catch (CompletionPaymentException|BusinessOutcomeException $exception) {
                    return $this->refusedCheckout($checkoutId, $cart, $customerContext, $buyer, $metadata, $statusBeforeCompletion, $exception);
                }

                [$order, $paymentOutcome] = $this->placeOrder($cart, $customerContext, $paymentInstrument);
            } catch (\Throwable $exception) {
                $this->saveOpenSession($checkoutId, $customerContext, $buyer, $metadata);

                throw $exception;
            }

            $permalinkUrl = $this->orderPermalinkBuilder->build($order, $requestContext);

            // The order is tied to the checkout before the payment runs, so a crash in between cannot lose it.
            // The session comes first: a reader that finds the completion row needs its rotated context token.
            $this->saveSession($checkoutId, $customerContext, $buyer, $metadata, $order, $paymentOutcome ?? CompletionPaymentResult::inProgress());
            $this->completionStore->complete($checkoutId, $order->getId(), OrderPlatform::fromRequestContext($requestContext));

            // "Order created" goes out before the payment runs: its transaction changes queue `order updated` webhooks.
            $this->webhookEmitter->emit($order->getId(), $salesChannelId);

            if (null === $paymentOutcome) {
                $paymentOutcome = $this->completionPayment->pay(
                    $order->getId(),
                    $customerContext,
                    $paymentInstrument,
                    $requestContext,
                    $permalinkUrl,
                    $this->errorUrl($checkoutId, $customerContext, $permalinkUrl),
                );
                $this->saveSession($checkoutId, $customerContext, $buyer, $metadata, $order, $paymentOutcome);
            }

            return $this->placedCheckout($checkoutId, $order, $customerContext, $permalinkUrl, $paymentOutcome);
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws UcpProtocolException when a completion of this checkout holds the lock
     */
    public function assertNotCompleting(string $checkoutId, string $salesChannelId): void
    {
        $this->lock($checkoutId, $salesChannelId)->release();
    }

    public function retryPayment(
        string $checkoutId,
        string $orderId,
        SalesChannelContext $salesChannelContext,
        RequestContext $requestContext,
        ?PaymentInstrument $paymentInstrument,
    ): Checkout {
        return $this->whileOrderCanBePaidAgain(
            $checkoutId,
            $orderId,
            $salesChannelContext,
            $requestContext,
            function (array $metadata, OrderEntity $order, string $permalinkUrl, CompletionPaymentResult $paymentOutcome) use ($checkoutId, $orderId, $paymentInstrument, $salesChannelContext, $requestContext): array {
                try {
                    $paymentOutcome = $this->completionPayment->retry(
                        $orderId,
                        $paymentInstrument,
                        $salesChannelContext,
                        $requestContext,
                        $permalinkUrl,
                        $this->errorUrl($checkoutId, $salesChannelContext, $permalinkUrl),
                    );
                } catch (CompletionPaymentException|BusinessOutcomeException $exception) {
                    $refusal = PaymentFailedMessage::ofRefusal($exception);
                    if (PaymentFailedMessage::isUnrecoverable($refusal)) {
                        $paymentOutcome = CompletionPaymentResult::failed(false);
                        $this->saveSession($checkoutId, $salesChannelContext, $this->sessionStore->buyer($metadata), $metadata, $order, $paymentOutcome);
                    }

                    return [$paymentOutcome, [$refusal]];
                }

                $this->saveSession($checkoutId, $salesChannelContext, $this->sessionStore->buyer($metadata), $metadata, $order, $paymentOutcome);

                return [$paymentOutcome, null];
            },
        );
    }

    public function markReadyToPayAgain(
        string $checkoutId,
        string $orderId,
        SalesChannelContext $salesChannelContext,
        RequestContext $requestContext,
    ): Checkout {
        return $this->whileOrderCanBePaidAgain(
            $checkoutId,
            $orderId,
            $salesChannelContext,
            $requestContext,
            function (array $metadata, OrderEntity $order) use ($checkoutId, $salesChannelContext): array {
                $paymentOutcome = CompletionPaymentResult::readyToPayAgain();
                $this->saveSession($checkoutId, $salesChannelContext, $this->sessionStore->buyer($metadata), $metadata, $order, $paymentOutcome);

                return [$paymentOutcome, null];
            },
        );
    }

    public function markCannotBePaidAgain(
        string $checkoutId,
        string $orderId,
        SalesChannelContext $salesChannelContext,
        RequestContext $requestContext,
        Message $refusal,
    ): Checkout {
        return $this->whileOrderCanBePaidAgain(
            $checkoutId,
            $orderId,
            $salesChannelContext,
            $requestContext,
            function (array $metadata, OrderEntity $order) use ($checkoutId, $salesChannelContext, $refusal): array {
                $paymentOutcome = CompletionPaymentResult::failed(false);
                $this->saveSession($checkoutId, $salesChannelContext, $this->sessionStore->buyer($metadata), $metadata, $order, $paymentOutcome);

                return [$paymentOutcome, [$refusal]];
            },
        );
    }

    /**
     * @param \Closure(array<string, mixed>, OrderEntity, string, CompletionPaymentResult): array{0: CompletionPaymentResult, 1: list<Message>|null} $whenOrderCanBePaidAgain
     */
    private function whileOrderCanBePaidAgain(
        string $checkoutId,
        string $orderId,
        SalesChannelContext $salesChannelContext,
        RequestContext $requestContext,
        \Closure $whenOrderCanBePaidAgain,
    ): Checkout {
        $lock = $this->lock($checkoutId, $salesChannelContext->getSalesChannelId());

        try {
            // Read again under the lock: another request may have paid the order in the meantime.
            $metadata = $this->sessionStore->load($checkoutId, $salesChannelContext->getSalesChannelId());
            $order = $this->orderGateway->getOrderForSalesChannelContext($orderId, $salesChannelContext, $metadata);
            $permalinkUrl = $this->orderPermalinkBuilder->build($order, $requestContext);
            $paymentOutcome = CompletionPaymentResult::ofPlacedOrder($metadata, $order);
            $messages = null;

            if ($paymentOutcome->canBePaidAgain()) {
                [$paymentOutcome, $messages] = $whenOrderCanBePaidAgain($metadata, $order, $permalinkUrl, $paymentOutcome);
            }

            return $this->placedCheckout($checkoutId, $order, $salesChannelContext, $permalinkUrl, $paymentOutcome, $messages);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{0: OrderEntity, 1: CompletionPaymentResult|null} the payment result is set when Shopware already ran the payment
     */
    private function placeOrder(Cart $cart, SalesChannelContext $context, ?PaymentInstrument $instrument): array
    {
        $frameworkContext = $context->getContext();
        $frameworkContext->addState(self::AGENT_COMPLETION_STATE);
        try {
            return [$this->orderGateway->placeOrder($cart, $context, $instrument), null];
        } catch (CartException $exception) {
            $orderId = $exception->getParameters()['orderId'] ?? null;
            if (CartException::CART_PAYMENT_INVALID_ORDER_STORED_CODE !== $exception->getErrorCode() || !\is_string($orderId)) {
                throw $exception;
            }

            // Shopware 6.5 and 6.6 capture a prepared payment inside the order route and keep the order when that fails.
            // Their payment processing skips a prepared handler, so paying again would report success without a capture.
            return [$this->orderGateway->getOrderForSalesChannelContext($orderId, $context), CompletionPaymentResult::failed(false)];
        } finally {
            $frameworkContext->removeState(self::AGENT_COMPLETION_STATE);
        }
    }

    private function lock(string $checkoutId, string $salesChannelId): LockInterface
    {
        $lock = $this->lockFactory->createLock(
            self::LOCK_KEY_PREFIX.$checkoutId.'.'.$salesChannelId,
            300.0,
        );

        if (!$lock->acquire(false)) {
            throw new UcpProtocolException(ProtocolErrorCode::InvalidRequest, 'Checkout completion is already processing; retry the same checkout id after the in-flight request finishes.');
        }

        return $lock;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function saveSession(string $checkoutId, SalesChannelContext $context, ?Buyer $buyer, array $metadata, OrderEntity $order, CompletionPaymentResult $paymentOutcome): void
    {
        $this->sessionStore->savePlacedOrder(
            $checkoutId,
            $context,
            $buyer,
            $this->sessionStore->guestAddress($metadata),
            $this->sessionStore->guestShippingAddress($metadata),
            $order,
            $paymentOutcome,
        );
    }

    /**
     * @param list<Message>|null $messages
     */
    private function placedCheckout(string $checkoutId, OrderEntity $order, SalesChannelContext $context, string $permalinkUrl, CompletionPaymentResult $paymentOutcome, ?array $messages = null): Checkout
    {
        return $this->mapper->toPlacedOrderCheckout(
            $order,
            $checkoutId,
            $order->getCurrency()?->getIsoCode() ?? $context->getCurrency()->getIsoCode(),
            $this->continueUrlBuilder->build($checkoutId, $context->getSalesChannelId()),
            $permalinkUrl,
            $this->legalLinkBuilder->build($context),
            $paymentOutcome,
            $messages,
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function refusedCheckout(string $checkoutId, Cart $cart, SalesChannelContext $context, ?Buyer $buyer, array $metadata, CheckoutStatus $status, CompletionPaymentException|BusinessOutcomeException $exception): Checkout
    {
        $this->saveOpenSession($checkoutId, $context, $buyer, $metadata);

        return $this->mapper->toCheckout(
            $cart,
            $context,
            $checkoutId,
            $status,
            $buyer,
            $this->continueUrlBuilder->build($checkoutId, $context->getSalesChannelId()),
            $this->legalLinkBuilder->build($context),
            [PaymentFailedMessage::recoverable($exception->getMessage())],
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function saveOpenSession(string $checkoutId, SalesChannelContext $context, ?Buyer $buyer, array $metadata): void
    {
        // Registering the guest rotated the context token and moved the cart with it, so the session has to follow.
        $this->sessionStore->saveSession(
            $context,
            false,
            $buyer,
            $this->sessionStore->guestAddress($metadata),
            $this->sessionStore->guestShippingAddress($metadata),
            $checkoutId,
        );
    }

    private function errorUrl(string $checkoutId, SalesChannelContext $context, string $permalinkUrl): string
    {
        return $this->continueUrlBuilder->build($checkoutId, $context->getSalesChannelId()) ?? $permalinkUrl;
    }
}
