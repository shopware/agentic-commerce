<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Domain\Common\MessageType;

/**
 * A rejected discount code in the words of the UCP discount extension.
 *
 * The extension asks a business to answer a code it cannot apply with a `warning` in `messages[]`,
 * whose code is one of six standard ones and whose `path` points at the code in
 * `$.discounts.codes` (discount.md, "Rejected Codes"). Shopware reports the same events as cart
 * errors under its own message keys, which this class translates. An error that is not listed
 * here is not a rejection the extension names and is left to the caller unchanged.
 *
 * @internal
 */
#[Package('checkout')]
final class DiscountRejection
{
    private const CODES_PATH = '$.discounts.codes';

    /**
     * Shopware message key to UCP code. `PromotionNotEligibleError` appends its reason to the key.
     * `promotion-not-eligible-already-redeemed` (redemption limit reached, without saying whether
     * it is the shop's or the customer's) and `promotion-not-eligible-specific-products` (the
     * cart holds nothing the promotion applies to) have no standard code and are not listed.
     */
    private const CODE_BY_MESSAGE_KEY = [
        'promotion-not-found' => 'discount_code_invalid',
        'promotion-not-eligible-already-added' => 'discount_code_already_applied',
        'promotion-excluded' => 'discount_code_combination_disallowed',
        'promotion-not-eligible-not-logged-in' => 'discount_code_user_not_logged_in',
        'promotion-not-eligible' => 'discount_code_user_ineligible',
    ];

    /**
     * @param list<string> $codes the codes the response reports in `discounts.codes`, whose position
     *                            the `path` names
     */
    public static function messageFor(Error $error, array $codes): ?Message
    {
        $code = self::CODE_BY_MESSAGE_KEY[$error->getMessageKey()] ?? null;
        if (null === $code) {
            return null;
        }

        return new Message(MessageType::Warning, $error->getMessage(), $code, self::path($error, $codes));
    }

    /**
     * Only an error that carries the submitted code can name its position. The others carry the
     * promotion's label, so they point at the list as a whole.
     *
     * @param list<string> $codes
     */
    private static function path(Error $error, array $codes): string
    {
        $submitted = $error->getParameters()['code'] ?? $error->getParameters()['name'] ?? null;
        if (!\is_string($submitted)) {
            return self::CODES_PATH;
        }

        foreach ($codes as $index => $code) {
            if (0 === strcasecmp($code, $submitted)) {
                return \sprintf('%s[%d]', self::CODES_PATH, $index);
            }
        }

        return self::CODES_PATH;
    }
}
