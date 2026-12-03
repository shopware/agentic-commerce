<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Provider;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCatalogGateway;
use Ucp\Sdk\Domain\Catalog\CatalogLookupQuery;
use Ucp\Sdk\Domain\Catalog\CatalogLookupResult;
use Ucp\Sdk\Domain\Catalog\CatalogSearchQuery;
use Ucp\Sdk\Domain\Catalog\CatalogSearchResult;
use Ucp\Sdk\Domain\Catalog\ProductDetail;
use Ucp\Sdk\Domain\Catalog\ProductQuery;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Provider\CatalogProviderInterface;

/**
 * Whether search and lookup are served for a sales channel is the runtime config's
 * `enabledCapabilities`, which the SDK enforces before a call gets here.
 *
 * @internal
 */
#[Package('inventory')]
final class ShopwareCatalogProvider implements CatalogProviderInterface
{
    public function __construct(
        private readonly ShopwareCatalogGateway $gateway,
    ) {
    }

    public function search(CatalogSearchQuery $query, RequestContext $context): CatalogSearchResult
    {
        return new CatalogSearchResult($this->gateway->search($query->query ?? '', $query->pagination?->limit, $context));
    }

    public function lookup(CatalogLookupQuery $query, RequestContext $context): CatalogLookupResult
    {
        return new CatalogLookupResult($this->gateway->lookup($query->ids, $context));
    }

    public function product(ProductQuery $query, RequestContext $context): ProductDetail
    {
        return new ProductDetail($this->gateway->getProduct($query->id, $context));
    }
}
