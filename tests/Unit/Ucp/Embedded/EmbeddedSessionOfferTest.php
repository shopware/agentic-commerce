<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Embedded;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedAuthToken;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedSessionOffer;
use Swag\AgenticCommerce\Ucp\Embedded\SessionContinuation;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Common\EmbeddedSession;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Enum\UcpProtocolVersion;
use Ucp\Sdk\Kernel\RequestContext;

/** @internal */
#[CoversClass(EmbeddedSessionOffer::class)]
#[CoversClass(SessionContinuation::class)]
final class EmbeddedSessionOfferTest extends TestCase
{
    private const MERCHANT_URL = 'https://shop.example/continue/checkout-1';

    private EmbeddedAuthToken $tokens;

    private EmbeddedSessionOffer $offer;

    /** @var list<Transport> */
    private array $enabledTransports = [Transport::Rest, Transport::Embedded];

    /** @var list<string> */
    private array $allowedEmbeddedOrigins = ['https://host.example'];

    /** @var list<string> */
    private array $embeddedFrameAncestors = ['https://host.example'];

    private ?string $tenantId = 'sales-channel-1';

    protected function setUp(): void
    {
        $this->tokens = new EmbeddedAuthToken('app-secret');
        $this->offer = new EmbeddedSessionOffer($this->tokens);
    }

    #[Test]
    public function aCheckoutOnAChannelThatServesTheEmbeddedPageContinuesThereWithATokenForThatPage(): void
    {
        $continuation = $this->offer->continuation('checkout', 'checkout-1', self::MERCHANT_URL, $this->context());

        self::assertEquals(new EmbeddedSession([], ['light', 'dark']), $continuation->embedded);
        self::assertStringStartsWith('https://shop.example/ucp/embedded/checkout/checkout-1?ec_auth=', (string) $continuation->continueUrl);
        self::assertTrue($this->tokens->verify($this->token($continuation, 'ec_auth'), 'sales-channel-1', 'checkout', 'checkout-1'));
    }

    #[Test]
    public function aCartContinuesOnTheEmbeddedCartPageWithItsTokenInEpAuth(): void
    {
        $continuation = $this->offer->continuation('cart', 'cart-token', null, $this->context());

        self::assertNotNull($continuation->embedded);
        self::assertStringStartsWith('https://shop.example/ucp/embedded/cart/cart-token?ep_auth=', (string) $continuation->continueUrl);
        self::assertTrue($this->tokens->verify($this->token($continuation, 'ep_auth'), 'sales-channel-1', 'cart', 'cart-token'));
    }

    #[Test]
    public function aRequestOnAVersionThatIsNotThePrimaryOneContinuesOnThatVersionsPage(): void
    {
        $continuation = $this->offer->continuation('checkout', 'checkout-1', null, $this->context(UcpProtocolVersion::V20260408));

        self::assertStringStartsWith('https://shop.example/ucp/2026-04-08/embedded/checkout/checkout-1?ec_auth=', (string) $continuation->continueUrl);
    }

    #[Test]
    public function theIdIsEncodedAsOnePathSegment(): void
    {
        $continuation = $this->offer->continuation('checkout', 'a/b c', null, $this->context());

        self::assertStringStartsWith('https://shop.example/ucp/embedded/checkout/a%2Fb%20c?ec_auth=', (string) $continuation->continueUrl);
    }

    #[Test]
    public function aChannelWithoutTheEmbeddedTransportKeepsTheMerchantUrlAndOffersNoBinding(): void
    {
        $this->enabledTransports = [Transport::Rest];

        self::assertEquals(new SessionContinuation(self::MERCHANT_URL), $this->offer->continuation('checkout', 'checkout-1', self::MERCHANT_URL, $this->context()));
    }

    #[Test]
    public function aChannelWithoutEmbeddedOriginsOffersNoBinding(): void
    {
        $this->allowedEmbeddedOrigins = [];

        self::assertEquals(new SessionContinuation(null), $this->offer->continuation('cart', 'cart-token', null, $this->context()));
    }

    #[Test]
    public function aChannelWithoutFrameAncestorsOffersNoBindingBecauseNoHostCouldFrameThePage(): void
    {
        $this->embeddedFrameAncestors = [];

        self::assertEquals(new SessionContinuation(self::MERCHANT_URL), $this->offer->continuation('checkout', 'checkout-1', self::MERCHANT_URL, $this->context()));
    }

    #[Test]
    public function aConfigurationWithoutTenantOffersNoBinding(): void
    {
        $this->tenantId = null;

        self::assertEquals(new SessionContinuation(self::MERCHANT_URL), $this->offer->continuation('checkout', 'checkout-1', self::MERCHANT_URL, $this->context()));
    }

    private function context(?UcpProtocolVersion $routeVersion = null): RequestContext
    {
        $configured = RuntimeConfig::builder('https://shop.example')->build();
        $config = $configured->toBuilder()
            ->withTenantId($this->tenantId)
            ->withTransport($configured->transport
                ->withEnabled($this->enabledTransports, [])
                ->withAllowedEmbeddedOrigins($this->allowedEmbeddedOrigins)
                ->withEmbeddedFrameAncestors($this->embeddedFrameAncestors))
            ->build();

        return new RequestContext(Transport::Rest, new HttpRequest('POST', 'https://shop.example/ucp/checkout-sessions'), $config, 'request-id', $routeVersion);
    }

    private function token(SessionContinuation $continuation, string $parameter): string
    {
        parse_str((string) parse_url((string) $continuation->continueUrl, \PHP_URL_QUERY), $query);
        self::assertIsString($query[$parameter] ?? null);

        return $query[$parameter];
    }
}
