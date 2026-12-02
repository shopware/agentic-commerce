<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Gateway;

/**
 * Converts Shopware's float prices to the integer minor units every UCP amount is expressed in.
 *
 * SDK 0.0.x did this itself, in `MonetaryAmount`; v1 removed that type and takes integers only.
 * The exponent is the ISO 4217 one, not the currency's rounding configured in Shopware: rounding
 * says how a price is displayed and charged, the exponent says what one unit on the wire is.
 *
 * @internal
 */
final class MinorUnits
{
    /**
     * ISO 4217 currencies whose minor unit is not the default two decimals; the SIX Group "List
     * One", as SDK 0.0.10 carried it. Unknown codes fall back to two.
     */
    private const ZERO_DECIMAL_CURRENCIES = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    private const THREE_DECIMAL_CURRENCIES = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];
    private const FOUR_DECIMAL_CURRENCIES = ['CLF', 'UYW'];

    private function __construct()
    {
    }

    public static function fromMajorUnits(float $amount, string $currency): int
    {
        return (int) round($amount * 10 ** self::exponent(strtoupper($currency)));
    }

    private static function exponent(string $currency): int
    {
        return match (true) {
            \in_array($currency, self::ZERO_DECIMAL_CURRENCIES, true) => 0,
            \in_array($currency, self::THREE_DECIMAL_CURRENCIES, true) => 3,
            \in_array($currency, self::FOUR_DECIMAL_CURRENCIES, true) => 4,
            default => 2,
        };
    }
}
