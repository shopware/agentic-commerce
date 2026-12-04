<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Checkout\Payment;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Provider\PaymentHandlerInterface;

/**
 * The payment handlers the business profile advertises for the sales channel of a request: the
 * registered handlers whose `descriptor()` is not null for it. A handler that the channel does not
 * offer answers null, so a handler the profile leaves out is not advertised on a checkout either.
 *
 * @internal
 */
#[Package('checkout')]
final class AdvertisedPaymentHandlers
{
    /**
     * @param iterable<PaymentHandlerInterface> $handlers
     */
    public function __construct(private readonly iterable $handlers)
    {
    }

    /**
     * @return list<string>
     */
    public function ids(RequestContext $context): array
    {
        return array_map(
            static fn (PaymentHandlerInterface $handler): string => (string) $handler->descriptor($context)?->id,
            $this->handlers($context),
        );
    }

    /**
     * @return list<PaymentHandlerInterface>
     */
    public function handlers(RequestContext $context): array
    {
        $advertised = [];

        foreach ($this->handlers as $handler) {
            if (null !== $handler->descriptor($context)) {
                $advertised[] = $handler;
            }
        }

        return $advertised;
    }
}
