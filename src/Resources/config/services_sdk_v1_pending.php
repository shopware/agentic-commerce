<?php

declare(strict_types=1);

/*
 * Service wiring parked on the SDK v1 integration branch: the original 0.0.x definitions of the
 * classes listed in sdk_v1_pending.php. Nothing loads this file. Each migration PR moves the
 * blocks it ports back into services.php, rewritten for v1, and deletes them here.
 */

use Swag\AgenticCommerce\Ucp\Adapter\ShopwareOrderAdapter;
use Swag\AgenticCommerce\Ucp\Capability\OrderCapability;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutWebhookUrlGuard;
use Swag\AgenticCommerce\Ucp\Embedded\ShopwareEmbeddedPageRenderer;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareDataMapper;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareDataMapperInterface;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutCancelTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutCompleteTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutCreateTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutGetTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutUpdateTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpOrderGetTool;
use Swag\AgenticCommerce\Ucp\Order\WebhookOrderLoader;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Ucp\Sdk\Adapter\OrderAdapterInterface;
use Ucp\Sdk\Contract\OrderCapabilityInterface;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPageRendererInterface;

return static function (ServicesConfigurator $services, bool $allowHttpLocalWebhookOverride): void {
    $services->alias(ShopwareDataMapperInterface::class, ShopwareDataMapper::class);

    $services->set(CheckoutWebhookUrlGuard::class)
        ->arg('$allowHttpLocalWebhookOverride', $allowHttpLocalWebhookOverride);

    $services->alias(OrderAdapterInterface::class, ShopwareOrderAdapter::class);

    $services->alias(OrderCapabilityInterface::class, OrderCapability::class);

    $services->set(WebhookOrderLoader::class)
        ->arg('$orderRepository', service('order.repository'));
    $services->alias(EmbeddedPageRendererInterface::class, ShopwareEmbeddedPageRenderer::class);

    // Store API MCP tools.

    $services->set(UcpCheckoutCreateTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCheckoutGetTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCheckoutUpdateTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCheckoutCompleteTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCheckoutCancelTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpOrderGetTool::class)->tag('shopware.store_api_mcp.tool');
};
