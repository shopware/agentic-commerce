<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Provider;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionStore;
use Swag\AgenticCommerce\Ucp\Checkout\OrderPermalinkBuilder;
use Swag\AgenticCommerce\Ucp\Gateway\OrderGatewayInterface;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderDeliveryHistory;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderMapper;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelContextResolver;
use Ucp\Sdk\Domain\Order\Order;
use Ucp\Sdk\Error\ResourceNotFoundException;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Provider\OrderProviderInterface;

/**
 * Reads an order a UCP checkout placed, for the platform that placed it.
 *
 * `shopping/order/index.md` ("Authorization") requires the business to authenticate an order read
 * and lets platform credentials reach the "orders originated by the platform". The credential is the
 * request signature: the order is served only when the request is signed by the platform whose
 * profile completed the checkout. An unsigned request, or one under the `off` or `log` policy whose
 * signature did not verify, claims a profile without proving it, so it reads nothing.
 *
 * The order is read through Shopware's store-api order route under the context the checkout placed
 * it with, as `checkout.get` reads a placed order. That context is the checkout session, which
 * Shopware expires with the context after a day; afterwards the order reads as not found, a retention
 * window the specification allows ("enforce data availability constraints").
 *
 * @internal
 */
#[Package('after-sales')]
final class ShopwareOrderProvider implements OrderProviderInterface
{
    public function __construct(
        private readonly CheckoutCompletionStoreInterface $completionStore,
        private readonly CheckoutSessionStore $sessionStore,
        private readonly SalesChannelContextResolver $contextResolver,
        private readonly OrderGatewayInterface $orderGateway,
        private readonly ShopwareOrderMapper $mapper,
        private readonly OrderPermalinkBuilder $permalinkBuilder,
        private readonly ShopwareOrderDeliveryHistory $deliveryHistory,
    ) {
    }

    public function find(string $id, RequestContext $context): ?Order
    {
        return ShopwareRequestRejectedException::guard(fn (): ?Order => $this->findOwnOrder($id, $context));
    }

    private function findOwnOrder(string $id, RequestContext $context): ?Order
    {
        $checkoutId = $this->completionStore->completedCheckoutId($id);
        $platform = $this->completionStore->orderPlatform($id);

        if (null === $checkoutId || null === $platform || !$this->isSignedBy($platform->scope, $context)) {
            return null;
        }

        $metadata = $this->sessionStore->load($checkoutId, $this->contextResolver->resolveSalesChannel($context)->salesChannelId);
        $token = $this->sessionStore->storedContextToken($metadata);
        if (null === $token) {
            return null;
        }

        $salesChannelContext = $this->contextResolver->resolve($token, $context);

        try {
            $order = $this->orderGateway->getOrderForSalesChannelContext($id, $salesChannelContext, $metadata);
        } catch (ResourceNotFoundException) {
            return null;
        }

        return $this->mapper->toOrder(
            $order,
            $checkoutId,
            $this->permalinkBuilder->build($order, $context),
            $order->getCurrency()?->getIsoCode() ?? $salesChannelContext->getCurrency()->getIsoCode(),
            $this->deliveryHistory->shippedAt($order, $salesChannelContext->getContext()),
        );
    }

    private function isSignedBy(string $platformScope, RequestContext $context): bool
    {
        $profile = $context->platformProfile();
        $signature = $context->signatureResult();

        return null !== $profile
            && null !== $signature
            && $signature->verified
            && hash_equals($platformScope, $profile->scopeHash());
    }
}
