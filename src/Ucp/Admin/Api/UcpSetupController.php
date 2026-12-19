<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Admin\Api;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupException;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupItemResult;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupOverviewProvider;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupPreparer;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The "Prepare sales channels" wizard: the client sends ids only, the server decides eligibility and config.
 *
 * @internal
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
#[Package('framework')]
final class UcpSetupController
{
    public const MAX_SALES_CHANNELS_PER_REQUEST = 20;

    public function __construct(
        private readonly UcpSetupOverviewProvider $overviewProvider,
        private readonly UcpSetupPreparer $preparer,
    ) {
    }

    #[Route(path: '/api/_admin/ucp/setup', name: 'api.action.swag_agentic_commerce.ucp.setup.overview', methods: ['GET'], defaults: [PlatformRequest::ATTRIBUTE_ACL => ['ucp.editor']])]
    public function overview(Context $context): JsonResponse
    {
        return new JsonResponse(['data' => $this->overviewProvider->overview($context)]);
    }

    #[Route(path: '/api/_admin/ucp/setup/prepare', name: 'api.action.swag_agentic_commerce.ucp.setup.prepare', methods: ['POST'], defaults: [PlatformRequest::ATTRIBUTE_ACL => ['ucp.editor']])]
    public function prepare(Request $request, Context $context): JsonResponse
    {
        $results = $this->preparer->prepare($this->salesChannelIds($request), $context);

        $count = static fn (callable $filter): int => \count(array_filter($results, $filter));

        return new JsonResponse(['data' => [
            'summary' => [
                'requested' => \count($results),
                'prepared' => $count(static fn (UcpSetupItemResult $result): bool => UcpSetupItemResult::STATUS_PREPARED === $result->status && !$result->hasWarnings()),
                'preparedWithWarnings' => $count(static fn (UcpSetupItemResult $result): bool => UcpSetupItemResult::STATUS_PREPARED === $result->status && $result->hasWarnings()),
                'alreadyActive' => $count(static fn (UcpSetupItemResult $result): bool => UcpSetupItemResult::STATUS_ALREADY_ACTIVE === $result->status),
                'failed' => $count(static fn (UcpSetupItemResult $result): bool => UcpSetupItemResult::STATUS_FAILED === $result->status),
            ],
            'results' => $results,
        ]]);
    }

    /**
     * @return list<string>
     */
    private function salesChannelIds(Request $request): array
    {
        try {
            $payload = $request->toArray();
        } catch (JsonException) {
            throw UcpSetupException::invalidPayload('the body must be a JSON object');
        }

        if (['salesChannelIds'] !== array_keys($payload)) {
            throw UcpSetupException::invalidPayload('the body must contain exactly the key "salesChannelIds"');
        }

        $ids = $payload['salesChannelIds'];
        if (!\is_array($ids) || [] === $ids || !array_is_list($ids)) {
            throw UcpSetupException::invalidPayload('"salesChannelIds" must be a non-empty list');
        }

        foreach ($ids as $id) {
            if (!\is_string($id) || 1 !== preg_match('/^[0-9a-f]{32}$/i', $id)) {
                throw UcpSetupException::invalidPayload('every sales channel id must be a 32 character hex id');
            }
        }

        $ids = array_values(array_unique(array_map('strtolower', $ids)));
        if (\count($ids) > self::MAX_SALES_CHANNELS_PER_REQUEST) {
            throw UcpSetupException::tooManySalesChannels(self::MAX_SALES_CHANNELS_PER_REQUEST);
        }

        return $ids;
    }
}
