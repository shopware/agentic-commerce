<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Gateway\MinorUnits;

/** @internal */
final class MinorUnitsTest extends TestCase
{
    #[Test]
    #[DataProvider('amounts')]
    public function testAMajorAmountBecomesMinorUnitsOfItsCurrency(float $amount, string $currency, int $expected): void
    {
        self::assertSame($expected, MinorUnits::fromMajorUnits($amount, $currency));
    }

    /**
     * @return iterable<string, array{float, string, int}>
     */
    public static function amounts(): iterable
    {
        yield 'two decimals' => [19.99, 'EUR', 1999];
        yield 'zero decimals' => [1500.0, 'JPY', 1500];
        yield 'three decimals' => [1.234, 'KWD', 1234];
        yield 'four decimals' => [1.2345, 'CLF', 12345];
        yield 'lower-case code' => [1.0, 'jpy', 1];
        yield 'unknown code falls back to two decimals' => [1.0, 'XYZ', 100];
        yield 'float noise is rounded away' => [0.1 + 0.2, 'EUR', 30];
        yield 'negative amount' => [-2.5, 'EUR', -250];
    }
}
