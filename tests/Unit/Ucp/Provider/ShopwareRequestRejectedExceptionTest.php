<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Provider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Exception\ProductNotFoundException;
use Shopware\Core\Framework\Uuid\Exception\InvalidUuidException;
use Swag\AgenticCommerce\Ucp\Provider\ShopwareRequestRejectedException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Ucp\Sdk\Error\ProtocolErrorCatalog;

/** @internal */
#[CoversClass(ShopwareRequestRejectedException::class)]
final class ShopwareRequestRejectedExceptionTest extends TestCase
{
    #[Test]
    public function testAProductIdThatIsNotHexIsTheCallersMistakeAndKeepsShopwaresMessage(): void
    {
        $shopwareException = new InvalidUuidException('not-a-uuid');

        $error = ProtocolErrorCatalog::resolve($this->rejectionOf($shopwareException));

        self::assertSame('invalid_request', $error->descriptor->ucpCode);
        self::assertSame(422, $error->descriptor->httpStatus);
        self::assertSame(-32602, $error->descriptor->jsonRpcCode);
        self::assertSame($shopwareException->getMessage(), $error->content);
    }

    #[Test]
    public function testTheShopwareExceptionStaysAttachedForTheLog(): void
    {
        $shopwareException = new ProductNotFoundException('missing-product');

        self::assertSame($shopwareException, $this->rejectionOf($shopwareException)->getPrevious());
    }

    #[Test]
    #[DataProvider('clientErrors')]
    public function testAClientErrorIsCarriedUnderTheUcpCodeForItsStatus(int $status, string $ucpCode): void
    {
        self::assertSame($ucpCode, $this->rejectionOf(new HttpException($status, 'Refused.'))->ucpErrorCode());
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function clientErrors(): iterable
    {
        yield 'bad request' => [400, 'invalid_request'];
        yield 'forbidden' => [403, 'invalid_request'];
        yield 'not found' => [404, 'not_found'];
        yield 'conflict' => [409, 'invalid_request'];
        yield 'payload too large' => [413, 'payload_too_large'];
        yield 'too many requests' => [429, 'rate_limited'];
        yield 'last client status' => [499, 'invalid_request'];
    }

    #[Test]
    public function testAServerFaultIsLeftForTheSdkToAnswerAsInternal(): void
    {
        $serverFault = new HttpException(500, 'Database host db-1 refused the connection.');
        self::assertSame('internal_error', ProtocolErrorCatalog::resolve($serverFault)->descriptor->ucpCode);

        $this->expectExceptionObject($serverFault);

        ShopwareRequestRejectedException::guard(static fn () => throw $serverFault);
    }

    #[Test]
    public function testAnExceptionWithoutAStatusIsNotTranslated(): void
    {
        $failure = new \LogicException('Unexpected state.');

        $this->expectExceptionObject($failure);

        ShopwareRequestRejectedException::guard(static fn () => throw $failure);
    }

    #[Test]
    public function testASuccessfulCallReturnsItsResult(): void
    {
        self::assertSame('cart', ShopwareRequestRejectedException::guard(static fn (): string => 'cart'));
    }

    private function rejectionOf(\Throwable $shopwareException): ShopwareRequestRejectedException
    {
        try {
            ShopwareRequestRejectedException::guard(static fn () => throw $shopwareException);
        } catch (\Throwable $thrown) {
            self::assertInstanceOf(ShopwareRequestRejectedException::class, $thrown, 'The Shopware exception was not translated.');

            return $thrown;
        }
    }
}
