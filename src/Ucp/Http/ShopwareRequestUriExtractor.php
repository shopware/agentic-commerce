<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Http;

use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Symfony\Component\HttpFoundation\Request;
use Ucp\Sdk\Symfony\Bridge\RequestUriExtractorInterface;

/**
 * Core's RequestTransformer strips a sales channel domain's path prefix (`/de`) from
 * `REQUEST_URI` and keeps the URI the client sent in a request attribute. The agent signed that
 * one, and the domain lookup needs its prefix, so the SDK is handed it from the start.
 *
 * Scheme and host come from Symfony, so a forwarding proxy counts only when it is trusted.
 *
 * @internal
 */
#[Package('framework')]
final class ShopwareRequestUriExtractor implements RequestUriExtractorInterface
{
    public function __construct(
        private readonly RequestUriExtractorInterface $inner,
    ) {
    }

    public function extract(Request $request): string
    {
        $originalRequestUri = $request->attributes->get(RequestTransformer::ORIGINAL_REQUEST_URI);
        if (!\is_string($originalRequestUri) || '' === $originalRequestUri) {
            return $this->inner->extract($request);
        }

        return $request->getSchemeAndHttpHost().$originalRequestUri;
    }
}
