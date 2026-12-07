<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Checkout\Payment;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Error\MessageSeverity;

/**
 * What the payment of a placed order means for its checkout.
 *
 * `Completed`: nothing is left for the agent to do. `CompleteInProgress`: the payment call has not
 * returned yet, or the buyer who placed the order is paying it. `RequiresEscalation`: the buyer has to finish
 * the payment at `$redirectUrl`. `Incomplete`: the payment failed; the agent may complete again
 * while `$retryable` holds. `ReadyForComplete`: the order is still unpaid, and Complete Checkout pays it again.
 *
 * @internal
 */
#[Package('checkout')]
final class CompletionPaymentResult
{
    public const SESSION_REDIRECT_URL_KEY = 'paymentRedirectUrl';
    public const SESSION_RETRYABLE_KEY = 'paymentRetryable';
    public const SESSION_BUYER_PAYS_KEY = 'paymentByBuyer';

    private const AWAITING_STATES = [
        OrderTransactionStates::STATE_OPEN,
        OrderTransactionStates::STATE_IN_PROGRESS,
        OrderTransactionStates::STATE_UNCONFIRMED,
        OrderTransactionStates::STATE_REMINDED,
    ];

    private const FAILED_STATES = [
        OrderTransactionStates::STATE_FAILED,
        OrderTransactionStates::STATE_CANCELLED,
    ];

    private function __construct(
        public readonly CheckoutStatus $status,
        public readonly ?string $redirectUrl = null,
        public readonly bool $retryable = true,
        public readonly bool $buyerPays = false,
    ) {
    }

    public static function completed(): self
    {
        return new self(CheckoutStatus::Completed);
    }

    public static function awaitsBuyer(string $redirectUrl): self
    {
        return new self(CheckoutStatus::RequiresEscalation, $redirectUrl);
    }

    public static function inProgress(): self
    {
        return new self(CheckoutStatus::CompleteInProgress);
    }

    /** The buyer placed the order themselves and is paying it at a payment provider. */
    public static function buyerIsPaying(): self
    {
        return new self(CheckoutStatus::CompleteInProgress, buyerPays: true);
    }

    /**
     * @param bool $retryable false when completing the checkout again cannot pay the order
     */
    public static function failed(bool $retryable = true): self
    {
        return new self(CheckoutStatus::Incomplete, null, $retryable);
    }

    public static function readyToPayAgain(): self
    {
        return new self(CheckoutStatus::ReadyForComplete);
    }

    /**
     * @param array<string, mixed> $sessionMetadata the checkout session as the completion saved it
     */
    public static function ofPlacedOrder(array $sessionMetadata, OrderEntity $order): self
    {
        $sessionStatus = $sessionMetadata['status'] ?? null;
        if (CheckoutStatus::Completed->value === $sessionStatus) {
            return self::completed();
        }

        $transactionState = self::latestTransaction($order)?->getStateMachineState()?->getTechnicalName();
        $failed = \in_array($transactionState, self::FAILED_STATES, true);
        if (null !== $transactionState && !$failed && !\in_array($transactionState, self::AWAITING_STATES, true)) {
            return self::completed();
        }

        if (CheckoutStatus::ReadyForComplete->value === $sessionStatus) {
            return self::readyToPayAgain();
        }

        if (!$failed && CheckoutStatus::RequiresEscalation->value === $sessionStatus) {
            $redirectUrl = $sessionMetadata[self::SESSION_REDIRECT_URL_KEY] ?? null;

            return \is_string($redirectUrl) && '' !== $redirectUrl ? self::awaitsBuyer($redirectUrl) : self::completed();
        }

        if (!$failed && CheckoutStatus::CompleteInProgress->value === $sessionStatus) {
            return true === ($sessionMetadata[self::SESSION_BUYER_PAYS_KEY] ?? null) ? self::buyerIsPaying() : self::inProgress();
        }

        return self::failed(false !== ($sessionMetadata[self::SESSION_RETRYABLE_KEY] ?? null));
    }

    /**
     * The state of an order the buyer placed in the shop, read from its newest transaction. The
     * shop's own payment handlers never redirect and leave the transaction open until the merchant
     * settles it, so on one of them an open transaction is as complete as an agent completion with
     * that handler. Any other handler is still collecting the payment while the transaction awaits it.
     */
    public static function ofBuyerPlacedOrder(OrderEntity $order): self
    {
        $transaction = self::latestTransaction($order);
        if (null === $transaction) {
            return self::completed();
        }

        $transactionState = $transaction->getStateMachineState()?->getTechnicalName() ?? OrderTransactionStates::STATE_OPEN;
        if (\in_array($transactionState, self::FAILED_STATES, true)) {
            return self::failed();
        }

        if (!\in_array($transactionState, self::AWAITING_STATES, true)) {
            return self::completed();
        }

        // Without a payment method to ask, the order counts as settled by the shop.
        $handlerIdentifier = $transaction->getPaymentMethod()?->getHandlerIdentifier() ?? PlacedOrderPaymentMethodGate::CORE_HANDLER_NAMESPACE;
        $settledByTheShop = OrderTransactionStates::STATE_OPEN === $transactionState
            && str_starts_with($handlerIdentifier, PlacedOrderPaymentMethodGate::CORE_HANDLER_NAMESPACE);

        return $settledByTheShop ? self::completed() : self::buyerIsPaying();
    }

    public function canBePaidAgain(): bool
    {
        // A payment call that is really running holds the completion lock, so one left in progress has died.
        // The buyer's own payment at a provider holds no lock, so it must not be taken for a dead call.
        return (CheckoutStatus::CompleteInProgress === $this->status && !$this->buyerPays)
            || CheckoutStatus::ReadyForComplete === $this->status
            || (CheckoutStatus::Incomplete === $this->status && $this->retryable);
    }

    /**
     * @return array<string, mixed> what the checkout session keeps next to its status
     */
    public function sessionData(): array
    {
        return array_filter([
            self::SESSION_REDIRECT_URL_KEY => $this->redirectUrl,
            self::SESSION_RETRYABLE_KEY => $this->retryable ? null : false,
            self::SESSION_BUYER_PAYS_KEY => $this->buyerPays ? true : null,
        ], static fn (mixed $value): bool => null !== $value);
    }

    public function continueUrl(?string $checkoutContinueUrl): ?string
    {
        return $this->redirectUrl ?? $checkoutContinueUrl;
    }

    /**
     * @return list<Message>
     */
    public function messages(): array
    {
        return match ($this->status) {
            CheckoutStatus::RequiresEscalation => [new Message(
                MessageType::Error,
                'The buyer has to confirm the payment. Hand the buyer over to continue_url.',
                'payment_requires_buyer_input',
                '$.payment',
                'plain',
                MessageSeverity::RequiresBuyerInput,
            )],
            CheckoutStatus::Incomplete => [$this->retryable
                ? PaymentFailedMessage::recoverable('The payment failed. The order is kept. Complete the checkout again with a payment instrument to pay it.')
                : new Message(
                    MessageType::Error,
                    'The payment failed and the order cannot be paid again through this checkout. The order is kept, and the shop has to settle it with the buyer.',
                    PaymentFailedMessage::CODE,
                    '$.payment.instruments[0]',
                    'plain',
                    MessageSeverity::Unrecoverable,
                )],
            default => [],
        };
    }

    private static function latestTransaction(OrderEntity $order): ?OrderTransactionEntity
    {
        $transactions = $order->getTransactions()?->getElements() ?? [];
        usort(
            $transactions,
            static fn (OrderTransactionEntity $a, OrderTransactionEntity $b): int => $b->getCreatedAt() <=> $a->getCreatedAt(),
        );

        return $transactions[0] ?? null;
    }
}
