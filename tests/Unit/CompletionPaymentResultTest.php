<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentResult;
use Ucp\Sdk\Domain\Checkout\CheckoutStatus;
use Ucp\Sdk\Domain\Common\MessageType;
use Ucp\Sdk\Error\MessageSeverity;

/** @internal */
#[CoversClass(CompletionPaymentResult::class)]
final class CompletionPaymentResultTest extends TestCase
{
    private const REDIRECT_URL = 'https://psp.example/pay/1';
    private const INVOICE_HANDLER = 'Shopware\\Core\\Checkout\\Payment\\Cart\\PaymentHandler\\InvoicePayment';
    private const PAYPAL_HANDLER = 'Swag\\PayPal\\Checkout\\Payment\\Handler\\PayPalPaymentHandler';

    #[Test]
    public function testACompletedSessionStaysCompletedWhileItsTransactionIsOpen(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::Completed->value],
            $this->order($this->transaction(OrderTransactionStates::STATE_OPEN, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::Completed, $result->status);
        self::assertNull($result->redirectUrl);
    }

    #[Test]
    public function testAnEscalatedSessionWithAnOpenTransactionStillAwaitsTheBuyerAtTheStoredRedirect(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::RequiresEscalation->value, CompletionPaymentResult::SESSION_REDIRECT_URL_KEY => self::REDIRECT_URL],
            $this->order($this->transaction(OrderTransactionStates::STATE_OPEN, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::RequiresEscalation, $result->status);
        self::assertSame(self::REDIRECT_URL, $result->redirectUrl);
    }

    #[Test]
    public function testAnEscalatedSessionWhoseTransactionWasRemindedStillAwaitsTheBuyer(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::RequiresEscalation->value, CompletionPaymentResult::SESSION_REDIRECT_URL_KEY => self::REDIRECT_URL],
            $this->order($this->transaction(OrderTransactionStates::STATE_REMINDED, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::RequiresEscalation, $result->status);
        self::assertSame(self::REDIRECT_URL, $result->redirectUrl);
    }

    #[Test]
    public function testAnEscalatedSessionWhoseTransactionIsPaidIsCompleted(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::RequiresEscalation->value, CompletionPaymentResult::SESSION_REDIRECT_URL_KEY => self::REDIRECT_URL],
            $this->order($this->transaction(OrderTransactionStates::STATE_PAID, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::Completed, $result->status);
        self::assertNull($result->redirectUrl);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failedTransactionStateProvider(): iterable
    {
        yield 'the payment provider declined' => [OrderTransactionStates::STATE_FAILED];
        yield 'the buyer cancelled at the payment provider' => [OrderTransactionStates::STATE_CANCELLED];
    }

    #[DataProvider('failedTransactionStateProvider')]
    #[Test]
    public function testAnEscalatedSessionWhoseTransactionEndedWithoutPaymentFailed(string $transactionState): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::RequiresEscalation->value, CompletionPaymentResult::SESSION_REDIRECT_URL_KEY => self::REDIRECT_URL],
            $this->order($this->transaction($transactionState, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::Incomplete, $result->status);
        self::assertNull($result->redirectUrl);
        self::assertTrue($result->canBePaidAgain());
    }

    #[Test]
    public function testAnIncompleteSessionWithAnOpenTransactionCanBePaidAgain(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::Incomplete->value],
            $this->order($this->transaction(OrderTransactionStates::STATE_OPEN, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::Incomplete, $result->status);
        self::assertTrue($result->canBePaidAgain());
    }

    #[Test]
    public function testASessionSavedBeforeThePaymentCallReadsInProgressWithoutAMessage(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::CompleteInProgress->value],
            $this->order($this->transaction(OrderTransactionStates::STATE_OPEN, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::CompleteInProgress, $result->status);
        self::assertSame([], $result->messages());
        self::assertTrue($result->canBePaidAgain(), 'A payment call that died must not block the checkout for good.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function transactionStatesOfARunningBuyerPayment(): iterable
    {
        yield 'the buyer is at the payment provider' => [OrderTransactionStates::STATE_OPEN];
        yield 'the payment provider is processing' => [OrderTransactionStates::STATE_IN_PROGRESS];
        yield 'the payment provider has not confirmed yet' => [OrderTransactionStates::STATE_UNCONFIRMED];
        yield 'the buyer was reminded' => [OrderTransactionStates::STATE_REMINDED];
    }

    #[Test]
    #[DataProvider('transactionStatesOfARunningBuyerPayment')]
    public function testAnOrderTheBuyerIsStillPayingCannotBePaidAgain(string $transactionState): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::CompleteInProgress->value, CompletionPaymentResult::SESSION_BUYER_PAYS_KEY => true],
            $this->order($this->transaction($transactionState, '2026-11-01 10:00:00', self::PAYPAL_HANDLER)),
        );

        self::assertSame(CheckoutStatus::CompleteInProgress, $result->status);
        self::assertFalse($result->canBePaidAgain());
        self::assertSame([CompletionPaymentResult::SESSION_BUYER_PAYS_KEY => true], $result->sessionData());
    }

    #[Test]
    #[DataProvider('failedTransactionStateProvider')]
    public function testAnOrderWhoseBuyerPaymentEndedWithoutPaymentCanBePaidAgain(string $transactionState): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::CompleteInProgress->value, CompletionPaymentResult::SESSION_BUYER_PAYS_KEY => true],
            $this->order($this->transaction($transactionState, '2026-11-01 10:00:00', self::PAYPAL_HANDLER)),
        );

        self::assertSame(CheckoutStatus::Incomplete, $result->status);
        self::assertTrue($result->canBePaidAgain());
        self::assertSame([], $result->sessionData());
    }

    #[Test]
    public function testAnOrderTheBuyerPaidIsCompleted(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::CompleteInProgress->value, CompletionPaymentResult::SESSION_BUYER_PAYS_KEY => true],
            $this->order($this->transaction(OrderTransactionStates::STATE_PAID, '2026-11-01 10:00:00', self::PAYPAL_HANDLER)),
        );

        self::assertSame(CheckoutStatus::Completed, $result->status);
        self::assertFalse($result->canBePaidAgain());
    }

    #[Test]
    public function testAPaymentCallThatDiedAfterTheTransactionFailedReadsFailed(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::CompleteInProgress->value],
            $this->order($this->transaction(OrderTransactionStates::STATE_FAILED, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::Incomplete, $result->status);
    }

    #[Test]
    public function testAPaymentCallThatDiedAfterTheChargeReadsCompleted(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::CompleteInProgress->value],
            $this->order($this->transaction(OrderTransactionStates::STATE_PAID, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::Completed, $result->status);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function payableTransactionStateProvider(): iterable
    {
        yield 'the payment provider declined' => [OrderTransactionStates::STATE_FAILED];
        yield 'the buyer cancelled at the payment provider' => [OrderTransactionStates::STATE_CANCELLED];
        yield 'the payment call died before it finished' => [OrderTransactionStates::STATE_OPEN];
    }

    #[DataProvider('payableTransactionStateProvider')]
    #[Test]
    public function testAReadySessionOfAnOrderThatIsNotPaidStaysReadyAndCanBePaidAgain(string $transactionState): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::ReadyForComplete->value],
            $this->order($this->transaction($transactionState, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::ReadyForComplete, $result->status);
        self::assertTrue($result->canBePaidAgain());
        self::assertSame([], $result->messages());
    }

    #[Test]
    public function testAReadySessionOfAnOrderPaidSinceIsCompleted(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::ReadyForComplete->value],
            $this->order($this->transaction(OrderTransactionStates::STATE_PAID, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::Completed, $result->status);
        self::assertFalse($result->canBePaidAgain());
    }

    #[Test]
    public function testAnOrderReadyToBePaidAgainCarriesNoSessionDataAndKeepsTheCheckoutContinueUrl(): void
    {
        $result = CompletionPaymentResult::readyToPayAgain();

        self::assertSame([], $result->sessionData());
        self::assertSame('https://shop.example/checkout/1', $result->continueUrl('https://shop.example/checkout/1'));
    }

    #[Test]
    public function testAnIncompleteSessionMarkedNotRetryableCannotBePaidAgain(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::Incomplete->value, CompletionPaymentResult::SESSION_RETRYABLE_KEY => false],
            $this->order($this->transaction(OrderTransactionStates::STATE_FAILED, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::Incomplete, $result->status);
        self::assertFalse($result->retryable);
        self::assertFalse($result->canBePaidAgain());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function settledTransactionStateProvider(): iterable
    {
        yield 'the order is paid' => [OrderTransactionStates::STATE_PAID];
        yield 'the payment is authorized' => [OrderTransactionStates::STATE_AUTHORIZED];
        yield 'the order is partly paid' => [OrderTransactionStates::STATE_PARTIALLY_PAID];
    }

    #[DataProvider('settledTransactionStateProvider')]
    #[Test]
    public function testASettledTransactionCompletesASessionSavedAsIncomplete(string $transactionState): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::Incomplete->value],
            $this->order($this->transaction($transactionState, '2026-11-01 10:00:00')),
        );

        self::assertSame(CheckoutStatus::Completed, $result->status);
        self::assertFalse($result->canBePaidAgain());
    }

    #[Test]
    public function testTheNewestTransactionDecides(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::RequiresEscalation->value, CompletionPaymentResult::SESSION_REDIRECT_URL_KEY => self::REDIRECT_URL],
            $this->order(
                $this->transaction(OrderTransactionStates::STATE_OPEN, '2026-11-01 10:05:00'),
                $this->transaction(OrderTransactionStates::STATE_FAILED, '2026-11-01 10:00:00'),
            ),
        );

        self::assertSame(CheckoutStatus::RequiresEscalation, $result->status);
        self::assertSame(self::REDIRECT_URL, $result->redirectUrl);
    }

    #[Test]
    public function testANewerPaidTransactionCompletesAnOrderWhosePaymentFailedBefore(): void
    {
        $result = CompletionPaymentResult::ofPlacedOrder(
            ['status' => CheckoutStatus::Incomplete->value],
            $this->order(
                $this->transaction(OrderTransactionStates::STATE_FAILED, '2026-11-01 10:00:00'),
                $this->transaction(OrderTransactionStates::STATE_PAID, '2026-11-01 10:05:00'),
            ),
        );

        self::assertSame(CheckoutStatus::Completed, $result->status);
    }

    #[Test]
    public function testOnlyARetryableFailureCanBePaidAgain(): void
    {
        self::assertTrue(CompletionPaymentResult::failed()->canBePaidAgain());
        self::assertFalse(CompletionPaymentResult::failed(false)->canBePaidAgain());
        self::assertFalse(CompletionPaymentResult::completed()->canBePaidAgain());
        self::assertFalse(CompletionPaymentResult::awaitsBuyer(self::REDIRECT_URL)->canBePaidAgain());
    }

    #[Test]
    public function testTheSessionKeepsTheRedirectOfAPaymentAwaitingTheBuyer(): void
    {
        self::assertSame(
            [CompletionPaymentResult::SESSION_REDIRECT_URL_KEY => self::REDIRECT_URL],
            CompletionPaymentResult::awaitsBuyer(self::REDIRECT_URL)->sessionData(),
        );
    }

    #[Test]
    public function testTheSessionMarksOnlyAFailureThatCannotBePaidAgain(): void
    {
        self::assertSame([CompletionPaymentResult::SESSION_RETRYABLE_KEY => false], CompletionPaymentResult::failed(false)->sessionData());
        self::assertSame([], CompletionPaymentResult::failed()->sessionData());
        self::assertSame([], CompletionPaymentResult::completed()->sessionData());
        self::assertSame([], CompletionPaymentResult::inProgress()->sessionData());
    }

    #[Test]
    public function testACompletedPaymentCarriesNoMessage(): void
    {
        self::assertSame([], CompletionPaymentResult::completed()->messages());
    }

    #[Test]
    public function testAPaymentAwaitingTheBuyerAsksForBuyerInput(): void
    {
        $messages = CompletionPaymentResult::awaitsBuyer(self::REDIRECT_URL)->messages();

        self::assertCount(1, $messages);
        self::assertSame(MessageType::Error, $messages[0]->type);
        self::assertSame(MessageSeverity::RequiresBuyerInput, $messages[0]->severity);
        self::assertSame('payment_requires_buyer_input', $messages[0]->code);
        self::assertSame('$.payment', $messages[0]->path);
    }

    #[Test]
    public function testAFailedPaymentIsRecoverable(): void
    {
        $messages = CompletionPaymentResult::failed()->messages();

        self::assertCount(1, $messages);
        self::assertSame(MessageType::Error, $messages[0]->type);
        self::assertSame(MessageSeverity::Recoverable, $messages[0]->severity);
        self::assertSame('payment_failed', $messages[0]->code);
        self::assertSame('$.payment.instruments[0]', $messages[0]->path);
    }

    #[Test]
    public function testAFailedPaymentThatCannotBePaidAgainIsUnrecoverable(): void
    {
        $messages = CompletionPaymentResult::failed(false)->messages();

        self::assertCount(1, $messages);
        self::assertSame(MessageType::Error, $messages[0]->type);
        self::assertSame(MessageSeverity::Unrecoverable, $messages[0]->severity);
        self::assertSame('payment_failed', $messages[0]->code);
        self::assertSame('$.payment.instruments[0]', $messages[0]->path);
    }

    #[Test]
    public function testAPaymentAwaitingTheBuyerContinuesAtTheRedirect(): void
    {
        self::assertSame(self::REDIRECT_URL, CompletionPaymentResult::awaitsBuyer(self::REDIRECT_URL)->continueUrl('https://shop.example/checkout/1'));
    }

    #[Test]
    public function testOtherPaymentStatesKeepTheCheckoutContinueUrl(): void
    {
        self::assertSame('https://shop.example/checkout/1', CompletionPaymentResult::completed()->continueUrl('https://shop.example/checkout/1'));
        self::assertSame('https://shop.example/checkout/1', CompletionPaymentResult::failed()->continueUrl('https://shop.example/checkout/1'));
        self::assertNull(CompletionPaymentResult::failed()->continueUrl(null));
    }

    #[Test]
    public function testABuyerPlacedOrderWithoutATransactionIsCompleted(): void
    {
        self::assertSame(CheckoutStatus::Completed, CompletionPaymentResult::ofBuyerPlacedOrder($this->order())->status);
    }

    #[Test]
    public function testABuyerPlacedOrderOpenOnTheShopsOwnPaymentMethodIsCompleted(): void
    {
        $order = $this->order($this->transaction(OrderTransactionStates::STATE_OPEN, '2026-01-01 10:00:00', self::INVOICE_HANDLER));

        self::assertSame(CheckoutStatus::Completed, CompletionPaymentResult::ofBuyerPlacedOrder($order)->status);
    }

    #[Test]
    public function testABuyerPlacedOrderOpenWithoutAPaymentMethodCountsAsSettledByTheShop(): void
    {
        $order = $this->order($this->transaction(OrderTransactionStates::STATE_OPEN, '2026-01-01 10:00:00'));

        self::assertSame(CheckoutStatus::Completed, CompletionPaymentResult::ofBuyerPlacedOrder($order)->status);
    }

    #[Test]
    #[DataProvider('externalPaymentHandlers')]
    public function testABuyerPlacedOrderOpenOnAnExternalPaymentHandlerIsInProgress(string $handlerIdentifier): void
    {
        $order = $this->order($this->transaction(OrderTransactionStates::STATE_OPEN, '2026-01-01 10:00:00', $handlerIdentifier));
        $payment = CompletionPaymentResult::ofBuyerPlacedOrder($order);

        self::assertSame(CheckoutStatus::CompleteInProgress, $payment->status);
        self::assertSame([], $payment->messages());
        self::assertFalse($payment->canBePaidAgain());
        self::assertSame([CompletionPaymentResult::SESSION_BUYER_PAYS_KEY => true], $payment->sessionData());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function externalPaymentHandlers(): iterable
    {
        yield 'payment extension' => [self::PAYPAL_HANDLER];
        yield 'app' => ['app\\SwagPayPalApp_paypal'];
    }

    #[Test]
    #[DataProvider('buyerPlacedAwaitingTransactionStates')]
    public function testABuyerPlacedOrderStillAwaitingItsPaymentIsInProgressOnEveryHandler(string $transactionState): void
    {
        $order = $this->order($this->transaction($transactionState, '2026-01-01 10:00:00', self::INVOICE_HANDLER));
        $payment = CompletionPaymentResult::ofBuyerPlacedOrder($order);

        self::assertSame(CheckoutStatus::CompleteInProgress, $payment->status);
        self::assertFalse($payment->canBePaidAgain());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function buyerPlacedAwaitingTransactionStates(): iterable
    {
        yield 'in progress' => [OrderTransactionStates::STATE_IN_PROGRESS];
        yield 'unconfirmed' => [OrderTransactionStates::STATE_UNCONFIRMED];
        yield 'reminded' => [OrderTransactionStates::STATE_REMINDED];
    }

    #[Test]
    #[DataProvider('buyerPlacedSettledTransactionStates')]
    public function testABuyerPlacedOrderWhosePaymentSettledIsCompleted(string $transactionState): void
    {
        $order = $this->order($this->transaction($transactionState, '2026-01-01 10:00:00', self::PAYPAL_HANDLER));

        self::assertSame(CheckoutStatus::Completed, CompletionPaymentResult::ofBuyerPlacedOrder($order)->status);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function buyerPlacedSettledTransactionStates(): iterable
    {
        yield 'paid' => [OrderTransactionStates::STATE_PAID];
        yield 'authorized' => [OrderTransactionStates::STATE_AUTHORIZED];
        yield 'partially paid' => [OrderTransactionStates::STATE_PARTIALLY_PAID];
    }

    #[Test]
    #[DataProvider('buyerPlacedEndedTransactionStates')]
    public function testABuyerPlacedOrderWhosePaymentEndedWithoutPaymentFailedAndCanBePaidAgain(string $transactionState): void
    {
        $order = $this->order($this->transaction($transactionState, '2026-01-01 10:00:00', self::PAYPAL_HANDLER));
        $payment = CompletionPaymentResult::ofBuyerPlacedOrder($order);

        self::assertSame(CheckoutStatus::Incomplete, $payment->status);
        self::assertTrue($payment->canBePaidAgain());
        self::assertSame([], $payment->sessionData());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function buyerPlacedEndedTransactionStates(): iterable
    {
        yield 'failed' => [OrderTransactionStates::STATE_FAILED];
        yield 'cancelled' => [OrderTransactionStates::STATE_CANCELLED];
    }

    #[Test]
    public function testTheNewestTransactionDecidesForABuyerPlacedOrder(): void
    {
        $order = $this->order(
            $this->transaction(OrderTransactionStates::STATE_FAILED, '2026-01-01 10:00:00', self::PAYPAL_HANDLER),
            $this->transaction(OrderTransactionStates::STATE_PAID, '2026-01-01 10:05:00', self::PAYPAL_HANDLER),
        );

        self::assertSame(CheckoutStatus::Completed, CompletionPaymentResult::ofBuyerPlacedOrder($order)->status);
    }

    private function order(OrderTransactionEntity ...$transactions): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setTransactions(new OrderTransactionCollection($transactions));

        return $order;
    }

    private function transaction(string $state, string $createdAt, ?string $handlerIdentifier = null): OrderTransactionEntity
    {
        $stateMachineState = new StateMachineStateEntity();
        $stateMachineState->setId(Uuid::randomHex());
        $stateMachineState->setTechnicalName($state);

        $transaction = new OrderTransactionEntity();
        $transaction->setId(Uuid::randomHex());
        $transaction->setCreatedAt(new \DateTimeImmutable($createdAt));
        $transaction->setStateMachineState($stateMachineState);

        if (null !== $handlerIdentifier) {
            $paymentMethod = new PaymentMethodEntity();
            $paymentMethod->setId(Uuid::randomHex());
            $paymentMethod->setHandlerIdentifier($handlerIdentifier);
            $transaction->setPaymentMethod($paymentMethod);
        }

        return $transaction;
    }
}
