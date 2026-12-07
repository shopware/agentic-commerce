<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Functional\Ucp;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Capability\UcpCapabilityCatalog;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The checks the SDK runs before an operation, through the booted test kernel.
 *
 * A request without a UCP-Agent header has no profile URL, which UCP answers with
 * `invalid_profile_url` (overview/index.md, Error Codes). The OAuth metadata is served only while
 * the channel enables identity linking (decision I1) on an https base URI. Under the strict
 * signature policy an unsigned REST or A2A request is refused as `signature_missing`, while the
 * embedded page is still served: a browser cannot sign an iframe load, so the page is authorized by
 * the `ep_auth` token that `continue_url` carries.
 *
 * Requests target `APP_URL`, the test database's default storefront sales-channel domain, as
 * Shopware's own functional tests do.
 *
 * @internal
 */
final class UcpRequestContextGuardTest extends TestCase
{
    use UcpFlowTestBehaviour;

    #[Test]
    public function testRuntimeRequestWithoutUcpAgentHeaderIsRejected(): void
    {
        $this->configureUcpRuntime();

        $this->browser->request('POST', $this->ucpDomain.'/ucp/v1/catalog/search', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => 'it-no-agent-'.uniqid('', true),
        ], '{"query":"smoke","limit":1}');
        $response = $this->browser->getResponse();

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('invalid_profile_url', $this->decode($response)['code'] ?? null);
    }

    #[Test]
    public function testOAuthMetadataIsNotServedWhileIdentityLinkingIsDisabled(): void
    {
        $this->configureUcpRuntime();

        $this->browser->request('GET', $this->ucpDomain.'/.well-known/oauth-authorization-server');
        $response = $this->browser->getResponse();

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertSame('endpoint_not_found', $this->decode($response)['code'] ?? null);
    }

    #[Test]
    public function testIdentityLinkingIsNotServedOnAnHttpChannel(): void
    {
        $this->configureUcpRuntime();
        self::assertStringStartsWith('http://', $this->ucpDomain);
        static::getContainer()->get(UcpConfigService::class)->saveConfig([
            'enabledCapabilities' => [...UcpCapabilityCatalog::defaultConfigKeys(), UcpCapabilityCatalog::CONFIG_IDENTITY_LINKING],
        ], $this->ucpSalesChannelId);

        $this->browser->request('GET', $this->ucpDomain.'/.well-known/oauth-authorization-server');
        $response = $this->browser->getResponse();

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('endpoint_not_found', $this->decode($response)['code'] ?? null);
    }

    #[Test]
    public function testUnsignedCatalogSearchIsRejectedUnderStrictSignaturePolicy(): void
    {
        $this->configureUcpRuntime();
        $this->saveTransportConfig('strict');

        $response = $this->ucpRequest('POST', '/ucp/v1/catalog/search', ['query' => 'Kernel', 'limit' => 1]);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame('signature_missing', $this->decode($response)['code'] ?? null);
    }

    #[Test]
    public function testUnsignedA2aRequestIsRejectedUnderStrictSignaturePolicy(): void
    {
        $this->configureUcpRuntime();
        $this->saveTransportConfig('strict');

        $response = $this->ucpRequest('POST', '/ucp/a2a', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'catalog.search',
            'params' => ['query' => 'Kernel', 'limit' => 1],
        ]);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $payload = $this->decode($response);
        self::assertSame('signature_missing', $payload['error']['data']['code'] ?? null);
        self::assertArrayNotHasKey('result', $payload);
    }

    #[Test]
    public function testUnsignedEmbeddedCartPageIsServedUnderStrictSignaturePolicy(): void
    {
        $this->configureUcpRuntime();
        $this->saveTransportConfig('log');
        $productId = $this->seedStorefrontProduct('Kernel Test Album');
        $create = $this->ucpRequest('POST', '/ucp/v1/carts', [
            'line_items' => [['item' => ['id' => $productId], 'quantity' => 1]],
        ]);
        self::assertSame(Response::HTTP_CREATED, $create->getStatusCode(), (string) $create->getContent());
        $continueUrl = $this->decode($create)['continue_url'] ?? null;
        self::assertIsString($continueUrl);
        self::assertStringContainsString('ep_auth=', $continueUrl);
        $this->saveTransportConfig('strict');

        // A browser loading the iframe: no UCP-Agent, no signature, no Origin.
        $this->browser->request('GET', $continueUrl);
        $response = $this->browser->getResponse();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
    }

    private function saveTransportConfig(string $signaturePolicy): void
    {
        $config = static::getContainer()->get(UcpConfigService::class)->saveConfig([
            'signaturePolicy' => $signaturePolicy,
            'enabledTransports' => ['rest', 'a2a', 'embedded'],
            // EmbeddedSessionOffer offers the page, and EmbeddedResponseListener serves it, only
            // with both lists set (EM15).
            'embeddedAllowedOrigins' => [$this->ucpDomain],
            'embeddedFrameAncestors' => [$this->ucpDomain],
        ], $this->ucpSalesChannelId);

        self::assertSame($signaturePolicy, $config->signaturePolicy);
    }
}
