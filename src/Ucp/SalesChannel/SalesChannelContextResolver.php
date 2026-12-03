<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\SalesChannel;

use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Ucp\Sdk\Kernel\RequestContext;

/** @internal */
final class SalesChannelContextResolver
{
    public function __construct(
        private readonly SalesChannelDomainResolver $domainResolver,
        private readonly SalesChannelContextServiceInterface $contextService,
        private readonly SalesChannelContextPersister $contextPersister,
    ) {
    }

    public function resolve(string $token, RequestContext $requestContext): SalesChannelContext
    {
        $resolution = $this->requireResolution($requestContext);
        $customerId = $this->storedCustomerId($token, $resolution->salesChannelId);

        return $this->contextService->get(new SalesChannelContextServiceParameters(
            $resolution->salesChannelId,
            $token,
            $resolution->languageId,
            $resolution->currencyId,
            $resolution->domainId,
            null,
            $customerId,
        ));
    }

    public function resolveSalesChannel(RequestContext $requestContext): SalesChannelResolution
    {
        return $this->requireResolution($requestContext);
    }

    private function requireResolution(RequestContext $requestContext): SalesChannelResolution
    {
        // The same lookup ShopwareRuntimeConfigResolver made for this request, on the same public
        // URI, so the context is built for the channel the runtime config was. Not the base URI:
        // a configured profile domain replaces it and need not be a sales channel domain.
        $absoluteUri = $requestContext->request->absoluteUri;
        $resolution = $this->domainResolver->resolveByAbsoluteUri($absoluteUri);

        if (null !== $resolution) {
            return $resolution;
        }

        throw new \RuntimeException(\sprintf('Could not resolve a Shopware sales channel for "%s".', $absoluteUri));
    }

    private function storedCustomerId(string $token, string $salesChannelId): ?string
    {
        $payload = $this->contextPersister->load($token, $salesChannelId);
        $customerId = $payload['customerId'] ?? null;

        return \is_string($customerId) && '' !== $customerId ? $customerId : null;
    }
}
