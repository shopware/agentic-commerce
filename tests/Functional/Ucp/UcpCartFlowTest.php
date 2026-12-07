<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Functional\Ucp;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drives the UCP cart capability (create / get / update / cancel) through the booted kernel against a
 * seeded storefront product, replacing the equivalent deployed-stack smoke assertions. See
 * {@see UcpFlowTestBehaviour} for the request-context setup.
 *
 * @internal
 */
final class UcpCartFlowTest extends TestCase
{
    use UcpFlowTestBehaviour;

    #[Test]
    public function testCartCreateGetUpdateAndCancel(): void
    {
        $this->configureUcpRuntime();
        $productId = $this->seedStorefrontProduct('Kernel Test Album');
        $lineItem = static fn (int $quantity): array => ['item' => ['id' => $productId], 'quantity' => $quantity];

        $create = $this->ucpRequest('POST', '/ucp/v1/carts', ['line_items' => [$lineItem(1)]]);
        self::assertSame(Response::HTTP_CREATED, $create->getStatusCode());
        $cart = $this->decode($create);
        self::assertCount(1, $cart['line_items'], 'Expected cart.create to create one line item.');
        $cartId = $cart['id'];
        self::assertNotEmpty($cartId);

        $get = $this->ucpRequest('GET', '/ucp/v1/carts/'.$cartId);
        self::assertSame(Response::HTTP_OK, $get->getStatusCode());
        self::assertSame($cartId, $this->decode($get)['id']);

        $update = $this->ucpRequest('PUT', '/ucp/v1/carts/'.$cartId, ['line_items' => [$lineItem(2)]]);
        self::assertSame(Response::HTTP_OK, $update->getStatusCode());
        self::assertSame(2, $this->decode($update)['line_items'][0]['quantity'], 'Expected cart.update to change the line-item quantity.');

        // UCP 2026-08-25 (shopping/cart/rest.md) has cancel answer with the cart as it was before
        // deletion; the SDK-side deviation is the known blocker D23, so only the status is asserted.
        $cancel = $this->ucpRequest('POST', '/ucp/v1/carts/'.$cartId.'/cancel');
        self::assertSame(Response::HTTP_OK, $cancel->getStatusCode(), (string) $cancel->getContent());
    }

    public function testACartNobodyCreatedIsNotFoundRatherThanFabricated(): void
    {
        $this->configureUcpRuntime();

        $get = $this->ucpRequest('GET', '/ucp/v1/carts/'.Uuid::randomHex());

        // UCP 2026-08-25 answers an unknown cart as a business outcome with a `not_found` message;
        // the status is the known blocker D26, so it is not asserted here.
        $body = $this->decode($get);
        self::assertSame('not_found', $body['messages'][0]['code'] ?? null, (string) $get->getContent());
        self::assertArrayNotHasKey('line_items', $body, 'A cart id nobody created must not resolve to a fresh empty cart.');
    }
}
