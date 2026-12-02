<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Provider;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Provider\ShopwareDiscountProvider;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Cart\AppliedDiscount;
use Ucp\Sdk\Domain\Cart\Cart;
use Ucp\Sdk\Domain\Cart\Discounts;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\RequestContext;

/** @internal */
final class ShopwareDiscountProviderTest extends TestCase
{
    private RequestContext $context;

    protected function setUp(): void
    {
        $this->context = new RequestContext(
            Transport::Rest,
            new HttpRequest('POST', 'https://shop.test/ucp/2026-08-25/carts'),
            RuntimeConfig::builder('https://shop.test')->build(),
            'request-id',
        );
    }

    /**
     * The cart provider applied the codes as promotion line items, which is what recalculated
     * the totals. Applying them again here could only disagree with those totals.
     */
    #[Test]
    public function testTheDiscountsTheCartProviderAppliedAreTheAnswer(): void
    {
        $discounts = new Discounts(['SUMMER10'], [new AppliedDiscount('Summer Sale', 200, 'SUMMER10')]);
        $cart = new Cart('cart-token', [], 'EUR', [], null, null, null, null, $discounts);

        self::assertSame($discounts, (new ShopwareDiscountProvider())->apply($cart, ['SUMMER10'], $this->context));
    }

    #[Test]
    public function testACartWithoutDiscountsStillEchoesTheSubmittedCodes(): void
    {
        $cart = new Cart('cart-token', [], 'EUR', []);

        self::assertEquals(new Discounts(['UNKNOWN']), (new ShopwareDiscountProvider())->apply($cart, ['UNKNOWN'], $this->context));
    }
}
