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
use Shopware\Core\Checkout\Promotion\Cart\Error\PromotionNotFoundError;
use Swag\AgenticCommerce\Tests\Unit\CartErrorFixture;
use Swag\AgenticCommerce\Ucp\Gateway\DiscountRejection;
use Ucp\Sdk\Domain\Common\MessageType;

/** @internal */
#[CoversClass(DiscountRejection::class)]
final class DiscountRejectionTest extends TestCase
{
    /*
     * `PromotionNotEligibleError` takes only its name in the older Shopware versions this plugin supports; the reason that
     * ends up in the message key is newer, so its variants are built as `CartErrorFixture`s with the key
     * and parameters the current core class reports.
     */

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
        yield 'promotion-not-eligible-already-added' => [new CartErrorFixture(Error::LEVEL_NOTICE, 'Promotion SUMMER20 is not eligible', 'promotion-not-eligible-already-added', false, ['name' => 'SUMMER20']), 'discount_code_already_applied'];
        yield 'promotion-excluded' => [new PromotionExcludedError('Summer Sale'), 'discount_code_combination_disallowed'];
        yield 'promotion-not-eligible-not-logged-in' => [new CartErrorFixture(Error::LEVEL_NOTICE, 'Promotion Summer Sale is not eligible', 'promotion-not-eligible-not-logged-in', false, ['name' => 'Summer Sale']), 'discount_code_user_not_logged_in'];
        yield 'promotion-not-eligible' => [new CartErrorFixture(Error::LEVEL_NOTICE, 'Promotion Summer Sale is not eligible', 'promotion-not-eligible', false, ['name' => 'Summer Sale']), 'discount_code_user_ineligible'];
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
        yield 'promotion-not-eligible-already-redeemed' => [new CartErrorFixture(Error::LEVEL_NOTICE, 'Promotion SUMMER20 is not eligible', 'promotion-not-eligible-already-redeemed', false, ['name' => 'SUMMER20'])];
        yield 'promotion-not-eligible-specific-products' => [new CartErrorFixture(Error::LEVEL_NOTICE, 'Promotion Summer Sale is not eligible', 'promotion-not-eligible-specific-products', false, ['name' => 'Summer Sale'])];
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
