<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Promotion\Cart\Error\AutoPromotionNotFoundError;
use Shopware\Core\Checkout\Promotion\Cart\Error\PromotionExcludedError;
use Shopware\Core\Checkout\Promotion\Cart\Error\PromotionNotEligibleError;
use Shopware\Core\Checkout\Promotion\Cart\Error\PromotionNotFoundError;
use Swag\AgenticCommerce\Tests\Unit\CartErrorFixture;
use Swag\AgenticCommerce\Ucp\Gateway\DiscountRejection;
use Ucp\Sdk\Domain\Common\MessageType;

/** @internal */
#[CoversClass(DiscountRejection::class)]
final class DiscountRejectionTest extends TestCase
{
    #[Test]
    #[DataProvider('rejections')]
    public function testAShopwarePromotionErrorIsReportedWithTheStandardRejectionCode(Error $error, string $expectedCode): void
    {
        $message = DiscountRejection::messageFor($error, ['SUMMER20']);

        self::assertNotNull($message);
        self::assertSame(MessageType::Warning, $message->type);
        self::assertSame($expectedCode, $message->code);
        self::assertSame($error->getMessage(), $message->content);
        self::assertNull($message->severity);
    }

    /**
     * @return iterable<string, array{Error, string}>
     */
    public static function rejections(): iterable
    {
        yield 'promotion-not-found' => [new PromotionNotFoundError('SUMMER20'), 'discount_code_invalid'];
        yield 'promotion-not-eligible-already-added' => [new PromotionNotEligibleError('SUMMER20', 'already-added', [], true), 'discount_code_already_applied'];
        yield 'promotion-excluded' => [new PromotionExcludedError('Summer Sale'), 'discount_code_combination_disallowed'];
        yield 'promotion-not-eligible-not-logged-in' => [new PromotionNotEligibleError('Summer Sale', 'not-logged-in'), 'discount_code_user_not_logged_in'];
        yield 'promotion-not-eligible' => [new PromotionNotEligibleError('Summer Sale', null, ['rule-id']), 'discount_code_user_ineligible'];
    }

    #[Test]
    #[DataProvider('unmappedErrors')]
    public function testAnErrorWithoutAStandardCodeIsLeftToTheCaller(Error $error): void
    {
        self::assertNull(DiscountRejection::messageFor($error, ['SUMMER20']));
    }

    /**
     * @return iterable<string, array{Error}>
     */
    public static function unmappedErrors(): iterable
    {
        yield 'promotion-not-eligible-already-redeemed' => [new PromotionNotEligibleError('SUMMER20', 'already-redeemed', [], true)];
        yield 'promotion-not-eligible-specific-products' => [new PromotionNotEligibleError('Summer Sale', 'specific-products')];
        yield 'auto-promotion-not-found' => [new AutoPromotionNotFoundError('Summer Sale')];
        yield 'an error of another module' => [new CartErrorFixture(Error::LEVEL_ERROR, 'Out of stock', 'product-stock-reached')];
    }

    #[Test]
    public function testTheMessagePointsAtTheSubmittedCodeByItsPosition(): void
    {
        $message = DiscountRejection::messageFor(new PromotionNotFoundError('SECOND'), ['FIRST', 'SECOND']);

        self::assertNotNull($message);
        self::assertSame('$.discounts.codes[1]', $message->path);
    }

    #[Test]
    public function testTheCodeIsMatchedCaseInsensitivelyAsTheSpecificationMatchesCodes(): void
    {
        $message = DiscountRejection::messageFor(new PromotionNotFoundError('summer20'), ['SUMMER20']);

        self::assertNotNull($message);
        self::assertSame('$.discounts.codes[0]', $message->path);
    }

    #[Test]
    public function testAnErrorThatNamesAPromotionInsteadOfACodePointsAtTheCodeList(): void
    {
        $message = DiscountRejection::messageFor(new PromotionExcludedError('Summer Sale'), ['SUMMER20']);

        self::assertNotNull($message);
        self::assertSame('$.discounts.codes', $message->path);
    }
}
