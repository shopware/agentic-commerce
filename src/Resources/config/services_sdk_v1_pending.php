<?php

declare(strict_types=1);

/*
 * Service wiring parked on the SDK v1 integration branch: the original 0.0.x definitions of the
 * classes listed in sdk_v1_pending.php. Nothing loads this file. Each migration PR moves the
 * blocks it ports back into services.php, rewritten for v1, and deletes them here.
 */

use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\CashPayment;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\InvoicePayment;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PrePayment;
use Shopware\Core\Content\Product\SalesChannel\ProductListRoute;
use Swag\AgenticCommerce\Ucp\Adapter\ShopwareCartAdapter;
use Swag\AgenticCommerce\Ucp\Adapter\ShopwareCatalogAdapter;
use Swag\AgenticCommerce\Ucp\Adapter\ShopwareCheckoutAdapter;
use Swag\AgenticCommerce\Ucp\Adapter\ShopwareDiscountAdapter;
use Swag\AgenticCommerce\Ucp\Adapter\ShopwareOrderAdapter;
use Swag\AgenticCommerce\Ucp\Admin\Api\UcpAdminController;
use Swag\AgenticCommerce\Ucp\Capability\CartCapability;
use Swag\AgenticCommerce\Ucp\Capability\CatalogCapability;
use Swag\AgenticCommerce\Ucp\Capability\CheckoutCapability;
use Swag\AgenticCommerce\Ucp\Capability\DiscountCapability;
use Swag\AgenticCommerce\Ucp\Capability\IdentityLinkingCapability;
use Swag\AgenticCommerce\Ucp\Capability\OrderCapability;
use Swag\AgenticCommerce\Ucp\Capability\PaymentTokenizationCapability;
use Swag\AgenticCommerce\Ucp\Capability\UcpExtensionAvailability;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutLegalLinkBuilder;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionManager;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionManagerInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutWebhookUrlGuard;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\AbstractCompletionPaymentApplier;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\AdvertisedPaymentHandlers;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentGate;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentProcessor;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\RegisteredHandlerCompletionPayment;
use Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigurationResolver;
use Swag\AgenticCommerce\Ucp\Customer\GuestCustomerContextProvisioner;
use Swag\AgenticCommerce\Ucp\Customer\GuestCustomerContextProvisionerInterface;
use Swag\AgenticCommerce\Ucp\Embedded\ShopwareEmbeddedPageRenderer;
use Swag\AgenticCommerce\Ucp\Gateway\OrderGatewayInterface;
use Swag\AgenticCommerce\Ucp\Gateway\OrderPaymentGatewayInterface;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareCatalogGateway;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareDataMapper;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareDataMapperInterface;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderGateway;
use Swag\AgenticCommerce\Ucp\Gateway\ShopwareOrderPaymentGateway;
use Swag\AgenticCommerce\Ucp\Http\ConfiguredUrlSafetyValidatorFactory;
use Swag\AgenticCommerce\Ucp\Http\PathPrefixRestoringRequestContextFactory;
use Swag\AgenticCommerce\Ucp\Http\PathPrefixRestoringResponseSignatureService;
use Swag\AgenticCommerce\Ucp\Identity\ShopwareIdentityLinkingAdapter;
use Swag\AgenticCommerce\Ucp\Identity\UcpOAuthScopeRegistry;
use Swag\AgenticCommerce\Ucp\Mcp\Api\UcpMcpProxyController;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCartCancelTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCartCreateTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCartGetTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCartUpdateTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCatalogLookupTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCatalogSearchTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutCancelTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutCompleteTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutCreateTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutGetTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpCheckoutUpdateTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpDiscountApplyTool;
use Swag\AgenticCommerce\Ucp\Mcp\Tool\UcpOrderGetTool;
use Swag\AgenticCommerce\Ucp\Negotiation\AdvertisedPaymentHandlerNegotiator;
use Swag\AgenticCommerce\Ucp\Negotiation\VersionNegotiationCounter;
use Swag\AgenticCommerce\Ucp\Payment\SalesChannelPaymentMethods;
use Swag\AgenticCommerce\Ucp\Payment\ShopwareOfflinePaymentHandler;

use function Symfony\Component\DependencyInjection\Loader\Configurator\env;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

use Ucp\Sdk\Adapter\CartAdapterInterface;
use Ucp\Sdk\Adapter\CatalogAdapterInterface;
use Ucp\Sdk\Adapter\CheckoutAdapterInterface;
use Ucp\Sdk\Adapter\DiscountAdapterInterface;
use Ucp\Sdk\Adapter\OrderAdapterInterface;
use Ucp\Sdk\Adapter\PaymentAwareCheckoutAdapterInterface;
use Ucp\Sdk\Contract\CartCapabilityInterface;
use Ucp\Sdk\Contract\CatalogCapabilityInterface;
use Ucp\Sdk\Contract\CheckoutCapabilityInterface;
use Ucp\Sdk\Contract\DiscountCapabilityInterface;
use Ucp\Sdk\Contract\IdentityLinkingCapabilityInterface;
use Ucp\Sdk\Contract\OrderCapabilityInterface;
use Ucp\Sdk\Contract\TokenizationCapabilityInterface;
use Ucp\Sdk\Service\CapabilityNegotiatorInterface;
use Ucp\Sdk\Service\HttpRequestContextFactoryInterface;
use Ucp\Sdk\Service\ProfileBuilderInterface;
use Ucp\Sdk\Service\ResponseSignatureServiceInterface;
use Ucp\Sdk\Service\RuntimeConfigurationResolverInterface;
use Ucp\Sdk\Symfony\Bridge\EmbeddedPageRendererInterface;

return static function (ServicesConfigurator $services, bool $allowHttpLocalWebhookOverride): void {
    // Its own monolog channel, so a shop can keep these counters with one handler entry
    // while the default production setup goes on dropping everything below error.
    // See docs/ucp-version-support.md.
    $services->set(VersionNegotiationCounter::class)
        ->tag('kernel.event_subscriber')
        ->tag('monolog.logger', ['channel' => 'ucp_negotiation']);

    $services->set(CheckoutLegalLinkBuilder::class)
        ->arg('$cmsPageRepository', service('cms_page.repository'));

    $services->set(ShopwareCatalogGateway::class)
        ->arg('$productListRoute', service(ProductListRoute::class));

    $services->alias(CheckoutSessionManagerInterface::class, CheckoutSessionManager::class);
    $services->alias(GuestCustomerContextProvisionerInterface::class, GuestCustomerContextProvisioner::class);
    $services->alias(ShopwareDataMapperInterface::class, ShopwareDataMapper::class);
    $services->alias(OrderGatewayInterface::class, ShopwareOrderGateway::class);
    $services->alias(OrderPaymentGatewayInterface::class, ShopwareOrderPaymentGateway::class);

    $services->set(CheckoutWebhookUrlGuard::class)
        ->arg('$allowHttpLocalWebhookOverride', $allowHttpLocalWebhookOverride);

    // Reached only for an instrument naming a handler the profile advertises. Replacing it is the
    // whole integration: alias your own service here and the instrument reaches it.
    // See docs/completion-payment.md.
    $services->alias(AbstractCompletionPaymentApplier::class, RegisteredHandlerCompletionPayment::class);

    $services->set(CompletionPaymentProcessor::class)
        ->arg('$logger', service('logger')->nullOnInvalid());

    // Lazy, as a direct reference recurses without end: profile builder, capability registry, checkout capability, adapter, the gate.
    $services->set(AdvertisedPaymentHandlers::class)
        ->arg('$profileBuilder', service_closure(ProfileBuilderInterface::class));

    $services->set(CompletionPaymentGate::class)
        ->arg('$logger', service('logger')->nullOnInvalid());

    $services->set(AdvertisedPaymentHandlerNegotiator::class)
        ->decorate(CapabilityNegotiatorInterface::class)
        ->arg('$inner', service('.inner'));

    $services->set(SalesChannelPaymentMethods::class)
        ->arg('$paymentMethodRepository', service('payment_method.repository'));

    $services->alias(CatalogAdapterInterface::class, ShopwareCatalogAdapter::class);
    $services->alias(CartAdapterInterface::class, ShopwareCartAdapter::class);
    $services->alias(CheckoutAdapterInterface::class, ShopwareCheckoutAdapter::class);
    $services->alias(PaymentAwareCheckoutAdapterInterface::class, ShopwareCheckoutAdapter::class);
    $services->alias(DiscountAdapterInterface::class, ShopwareDiscountAdapter::class);
    $services->alias(OrderAdapterInterface::class, ShopwareOrderAdapter::class);

    $services->alias(CatalogCapabilityInterface::class, CatalogCapability::class);
    $services->alias(CartCapabilityInterface::class, CartCapability::class);
    $services->alias(CheckoutCapabilityInterface::class, CheckoutCapability::class);
    $services->alias(DiscountCapabilityInterface::class, DiscountCapability::class);
    $services->alias(OrderCapabilityInterface::class, OrderCapability::class);
    $services->alias(IdentityLinkingCapabilityInterface::class, IdentityLinkingCapability::class);
    $services->alias(TokenizationCapabilityInterface::class, PaymentTokenizationCapability::class);
    $services->alias(EmbeddedPageRendererInterface::class, ShopwareEmbeddedPageRenderer::class);

    // Capabilities that collect tagged adapters via iteration.

    $services->set(IdentityLinkingCapability::class)
        ->arg('$adapterIterable', tagged_iterator('ucp_sdk.adapter.identity_linking'));

    $services->set(UcpExtensionAvailability::class)
        ->arg('$identityLinkingAdapterIterable', tagged_iterator('ucp_sdk.adapter.identity_linking'));

    $services->set(UcpOAuthScopeRegistry::class)
        ->arg('$scopeProviders', tagged_iterator('swag_agentic_commerce.ucp.oauth_scope_provider'));

    // Tagged service registrations.

    $services->set(ShopwareIdentityLinkingAdapter::class)
        ->tag('ucp_sdk.adapter.identity_linking');

    // One handler per offline payment method of core, each resolving to the method of the sales channel.
    foreach ([
        ShopwareOfflinePaymentHandler::INVOICE_ID => InvoicePayment::class,
        ShopwareOfflinePaymentHandler::PREPAYMENT_ID => PrePayment::class,
        ShopwareOfflinePaymentHandler::CASH_ON_DELIVERY_ID => CashPayment::class,
    ] as $handlerId => $coreHandlerClass) {
        $services->set('swag_agentic_commerce.ucp.payment_handler.'.$handlerId, ShopwareOfflinePaymentHandler::class)
            ->arg('$id', $handlerId)
            ->arg('$coreHandlerClass', $coreHandlerClass)
            ->tag('ucp_sdk.payment_handler');
    }

    // Store API MCP tools.

    $services->set(UcpCatalogSearchTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCatalogLookupTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCartCreateTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCartGetTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCartUpdateTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCartCancelTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpDiscountApplyTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCheckoutCreateTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCheckoutGetTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCheckoutUpdateTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCheckoutCompleteTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpCheckoutCancelTool::class)->tag('shopware.store_api_mcp.tool');
    $services->set(UcpOrderGetTool::class)->tag('shopware.store_api_mcp.tool');

    $services->set(UcpMcpProxyController::class)
        ->arg('$salesChannelRepository', service('sales_channel.repository'))
        ->tag('controller.service_arguments');

    $services->set(UcpAdminController::class)
        ->arg('$allowHttpLocalWebhookOverride', $allowHttpLocalWebhookOverride)
        ->tag('controller.service_arguments');

    // Feeds the shop's per-channel/global UCP allowlists into the SDK's URL-safety
    // validator; ReplaceSdkUrlSafetyValidatorPass swaps the SDK definition to this factory.
    $services->set(ConfiguredUrlSafetyValidatorFactory::class)
        ->arg('$profileFetchingDevelopmentMode', env('bool:default:defaults_bool_false:SWAG_AGENTIC_COMMERCE_UCP_PROFILE_FETCHING_DEVELOPMENT_MODE'))
        ->arg('$logger', service('logger')->nullOnInvalid());

    // The same development-mode switch the URL-safety validator gets (above). The SDK's
    // request-context factory reads it from the resolved RuntimeConfiguration, so without this
    // the shop could never act as its own agent locally, whatever the environment said.
    $services->set(ShopwareRuntimeConfigurationResolver::class)
        ->arg('$profileFetchingDevelopmentMode', env('bool:default:defaults_bool_false:SWAG_AGENTIC_COMMERCE_UCP_PROFILE_FETCHING_DEVELOPMENT_MODE'));
    $services->alias(RuntimeConfigurationResolverInterface::class, ShopwareRuntimeConfigurationResolver::class);
    $services->set(PathPrefixRestoringRequestContextFactory::class)
        ->decorate(HttpRequestContextFactoryInterface::class)
        ->arg('$inner', service('.inner'));
    $services->set(PathPrefixRestoringResponseSignatureService::class)
        ->decorate(ResponseSignatureServiceInterface::class)
        ->arg('$inner', service('.inner'));
};
