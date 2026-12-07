<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Admin\Api;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigException;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedAuthToken;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Issues the `ec_auth` token that opens one embedded cart or checkout page of a sales channel; see
 * {@see EmbeddedAuthToken} for the format. Until the plugin hands the token out in the embedded
 * `continue_url` (known blocker D36), this is how a merchant or a test opens the page. The token
 * shows a buyer's session, so issuing it needs `ucp.editor`.
 *
 * @internal
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
#[Package('checkout')]
final class UcpEmbeddedAuthController
{
    public function __construct(
        private readonly EmbeddedAuthToken $tokens,
    ) {
    }

    #[Route(path: '/api/_admin/ucp/sales-channels/{salesChannelId}/embedded-auth', name: 'api.action.swag_agentic_commerce.ucp.embedded_auth', methods: ['POST'], defaults: [PlatformRequest::ATTRIBUTE_ACL => ['ucp.editor']])]
    public function issue(string $salesChannelId, Request $request): JsonResponse
    {
        try {
            $payload = $request->toArray();
        } catch (JsonException) {
            throw UcpConfigException::invalidJsonPayload();
        }

        $type = $payload['type'] ?? null;
        if ('cart' !== $type && 'checkout' !== $type) {
            throw UcpConfigException::invalidValue('$.type', 'must be "cart" or "checkout"');
        }

        $id = $payload['id'] ?? null;
        if (!\is_string($id) || '' === $id) {
            throw UcpConfigException::invalidValue('$.id', 'must be a non-empty string');
        }

        $issued = $this->tokens->issue($salesChannelId, $type, $id);

        return new JsonResponse([
            'data' => [
                'token' => $issued->token,
                'expiresAt' => gmdate(\DATE_ATOM, $issued->expiresAt),
            ],
        ]);
    }
}
