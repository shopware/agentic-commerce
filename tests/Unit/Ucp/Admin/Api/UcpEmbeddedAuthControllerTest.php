<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Admin\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Admin\Api\UcpEmbeddedAuthController;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigException;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedAuthToken;
use Symfony\Component\HttpFoundation\Request;

/** @internal */
#[CoversClass(UcpEmbeddedAuthController::class)]
final class UcpEmbeddedAuthControllerTest extends TestCase
{
    private EmbeddedAuthToken $tokens;

    private UcpEmbeddedAuthController $controller;

    protected function setUp(): void
    {
        $this->tokens = new EmbeddedAuthToken('app-secret');
        $this->controller = new UcpEmbeddedAuthController($this->tokens);
    }

    #[Test]
    public function itIssuesATokenForThePageOfTheSalesChannel(): void
    {
        $response = $this->controller->issue('sales-channel-1', $this->request(['type' => 'checkout', 'id' => 'checkout-1']));

        $data = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['data'];
        self::assertTrue($this->tokens->verify($data['token'], 'sales-channel-1', 'checkout', 'checkout-1'));
        self::assertFalse($this->tokens->verify($data['token'], 'sales-channel-2', 'checkout', 'checkout-1'));
        self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DATE_ATOM, $data['expiresAt']));
    }

    #[Test]
    public function aBodyThatIsNoJsonIsRefused(): void
    {
        $this->expectException(UcpConfigException::class);

        $this->controller->issue('sales-channel-1', new Request(content: 'not json'));
    }

    #[Test]
    public function aPageTypeWithoutAResourceIsRefused(): void
    {
        $this->expectException(UcpConfigException::class);
        $this->expectExceptionMessage('$.type');

        $this->controller->issue('sales-channel-1', $this->request(['type' => 'payment-action', 'id' => 'checkout-1']));
    }

    #[Test]
    public function aMissingIdIsRefused(): void
    {
        $this->expectException(UcpConfigException::class);
        $this->expectExceptionMessage('$.id');

        $this->controller->issue('sales-channel-1', $this->request(['type' => 'cart', 'id' => '']));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body): Request
    {
        return new Request(content: json_encode($body, \JSON_THROW_ON_ERROR));
    }
}
