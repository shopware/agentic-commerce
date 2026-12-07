<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Embedded;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedAuthToken;
use Swag\AgenticCommerce\Ucp\Embedded\IssuedEmbeddedAuthToken;

/** @internal */
#[CoversClass(EmbeddedAuthToken::class)]
#[CoversClass(IssuedEmbeddedAuthToken::class)]
final class EmbeddedAuthTokenTest extends TestCase
{
    private EmbeddedAuthToken $tokens;

    protected function setUp(): void
    {
        $this->tokens = new EmbeddedAuthToken('app-secret');
    }

    #[Test]
    public function aTokenOpensThePageItWasIssuedFor(): void
    {
        $issued = $this->tokens->issue('sales-channel-1', 'checkout', 'checkout-1');

        self::assertTrue($this->tokens->verify($issued->token, 'sales-channel-1', 'checkout', 'checkout-1'));
        self::assertMatchesRegularExpression('/^v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $issued->token);
        self::assertEqualsWithDelta(time() + EmbeddedAuthToken::DEFAULT_TTL_SECONDS, $issued->expiresAt, 5);
    }

    #[Test]
    public function aTokenOpensNoOtherSalesChannelTypeOrResource(): void
    {
        $token = $this->tokens->issue('sales-channel-1', 'checkout', 'checkout-1')->token;

        self::assertFalse($this->tokens->verify($token, 'sales-channel-2', 'checkout', 'checkout-1'));
        self::assertFalse($this->tokens->verify($token, 'sales-channel-1', 'cart', 'checkout-1'));
        self::assertFalse($this->tokens->verify($token, 'sales-channel-1', 'checkout', 'checkout-2'));
    }

    #[Test]
    public function anExpiredTokenIsRefused(): void
    {
        $expired = (new EmbeddedAuthToken('app-secret', -1))->issue('sales-channel-1', 'cart', 'cart-1');

        self::assertFalse($this->tokens->verify($expired->token, 'sales-channel-1', 'cart', 'cart-1'));
    }

    #[Test]
    public function aTokenIssuedWithAnotherSecretIsRefused(): void
    {
        $foreign = (new EmbeddedAuthToken('other-secret'))->issue('sales-channel-1', 'cart', 'cart-1');

        self::assertFalse($this->tokens->verify($foreign->token, 'sales-channel-1', 'cart', 'cart-1'));
    }

    #[Test]
    public function aTokenWithAChangedPayloadIsRefused(): void
    {
        [$version, , $mac] = explode('.', $this->tokens->issue('sales-channel-1', 'cart', 'cart-1')->token);
        $forged = rtrim(strtr(base64_encode('{"sc":"sales-channel-1","t":"cart","id":"cart-2","exp":4102444800}'), '+/', '-_'), '=');

        self::assertFalse($this->tokens->verify($version.'.'.$forged.'.'.$mac, 'sales-channel-1', 'cart', 'cart-2'));
    }

    #[Test]
    public function malformedTokensAreRefused(): void
    {
        foreach (['', 'v1', 'v1..', 'v2.abc.def', 'v1.abc.de+f', 'v1.abc.def.ghi'] as $token) {
            self::assertFalse($this->tokens->verify($token, 'sales-channel-1', 'cart', 'cart-1'), $token);
        }
    }

    #[Test]
    public function anEmptySecretIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new EmbeddedAuthToken('');
    }
}
