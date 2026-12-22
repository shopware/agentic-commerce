<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use GuzzleHttp\Client;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartDeleteRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemAddRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemRemoveRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartItemUpdateRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartLoadRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\AbstractCartOrderRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartDeleteRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartItemAddRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartItemRemoveRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartItemUpdateRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartLoadRoute;
use Shopware\Core\Checkout\Cart\SalesChannel\CartOrderRoute;
use Shopware\Core\Checkout\Customer\SalesChannel\AbstractRegisterRoute;
use Shopware\Core\Checkout\Customer\SalesChannel\RegisterRoute;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractOrderRoute;
use Shopware\Core\Checkout\Order\SalesChannel\AbstractSetPaymentOrderRoute;
use Shopware\Core\Checkout\Order\SalesChannel\OrderRoute;
use Shopware\Core\Checkout\Order\SalesChannel\SetPaymentOrderRoute;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\CashPayment;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\InvoicePayment;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PrePayment;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractHandlePaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\HandlePaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRoute;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductListRoute;
use Shopware\Core\Content\Product\SalesChannel\Detail\AbstractProductDetailRoute;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductDetailRoute;
use Shopware\Core\Content\Product\SalesChannel\ProductListRoute;
use Shopware\Core\Content\Product\SalesChannel\Search\AbstractProductSearchRoute;
use Shopware\Core\Content\Product\SalesChannel\Search\ProductSearchRoute;
use Shopware\Core\Content\ProductExport\ProductExportDefinition;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\System\Country\SalesChannel\AbstractCountryRoute;
use Shopware\Core\System\Country\SalesChannel\CountryRoute;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannel\ContextSwitchRoute;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\System\SystemConfig\Util\ConfigReader;
use Swag\AgenticCommerce\AgenticFiles\AgenticFilesCoreBridgeInterface;
use Swag\AgenticCommerce\AgenticFiles\ApiCatalog\ApiCatalogController;
use Swag\AgenticCommerce\AgenticFiles\CoreSalesChannelFileBridge;
use Swag\AgenticCommerce\AgenticFiles\CoreSalesChannelFileFeature;
use Swag\AgenticCommerce\AgenticFiles\Fallback\FallbackAgenticFileController;
use Swag\AgenticCommerce\AgenticFiles\Fallback\FallbackAgenticFileRenderer;
use Swag\AgenticCommerce\AgenticFiles\Fallback\RemoveLeadingSpacesTwigExtension;
use Swag\AgenticCommerce\AgenticFiles\SalesChannelBaseUrlResolver;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Compatibility\Snippet\CountryAgnosticSnippetFinder;
use Swag\AgenticCommerce\Content\ProductExport\AgenticProductExportDefinition;
use Swag\AgenticCommerce\Content\ProductExport\AgenticProductExportHydrator;
use Swag\AgenticCommerce\Content\ProductExport\Provider\AgenticCommerceProductExportProviderRegistry;
use Swag\AgenticCommerce\Content\ProductExport\Provider\GoogleProductExportProvider;
use Swag\AgenticCommerce\Content\ProductExport\Provider\MetaProductExportProvider;
use Swag\AgenticCommerce\Content\ProductExport\Provider\OpenAiProductExportProvider;
use Swag\AgenticCommerce\Content\ProductExport\Service\EssentialCharacteristicsResolver;
use Swag\AgenticCommerce\Content\ProductExport\Service\JsonlAwareProductExportRenderer;
use Swag\AgenticCommerce\Content\ProductExport\Service\ProductMeasurementsResolver;
use Swag\AgenticCommerce\Content\ProductExport\Service\ValidatingProductExportFileHandler;
use Swag\AgenticCommerce\Content\ProductExport\Subscriber\AgenticCommerceProductExportCriteriaSubscriber;
use Swag\AgenticCommerce\Content\ProductExport\Subscriber\AgenticCommerceProductExportProviderContextSubscriber;
use Swag\AgenticCommerce\Content\ProductExport\Subscriber\JsonlContentTypeSubscriber;
use Swag\AgenticCommerce\Content\ProductExport\Tracking\Extension\CustomerSalesChannelTrackingExtension;
use Swag\AgenticCommerce\Content\ProductExport\Tracking\Extension\OrderSalesChannelTrackingExtension;
use Swag\AgenticCommerce\Content\ProductExport\Tracking\Extension\SalesChannelProductExportTrackingExtension;
use Swag\AgenticCommerce\Content\ProductExport\Tracking\SalesChannelTrackingCustomerDefinition;
use Swag\AgenticCommerce\Content\ProductExport\Tracking\SalesChannelTrackingListener;
use Swag\AgenticCommerce\Content\ProductExport\Tracking\SalesChannelTrackingOrderDefinition;
use Swag\AgenticCommerce\Content\ProductExport\Twig\AgenticProductExportExtension;
use Swag\AgenticCommerce\Content\ProductExport\Validator\GoogleProductExportValidator;
use Swag\AgenticCommerce\Content\ProductExport\Validator\JsonlRowParser;
use Swag\AgenticCommerce\Content\ProductExport\Validator\MetaProductExportValidator;
use Swag\AgenticCommerce\Content\ProductExport\Validator\OpenAiProductExportValidator;
use Swag\AgenticCommerce\SdkAvailability;
use Swag\AgenticCommerce\System\SalesChannel\AbstractSalesChannelTypeResolver;
use Swag\AgenticCommerce\System\SalesChannel\SalesChannelTypeResolver;
use Swag\AgenticCommerce\System\SalesChannel\Subscriber\AgenticCommerceSalesChannelTypeProtectionSubscriber;
use Swag\AgenticCommerce\System\SystemConfig\CompatConfigReader;
use Swag\AgenticCommerce\TestData\Catalogue\CatalogueSource;
use Swag\AgenticCommerce\TestData\Catalogue\ProductPicker;
use Swag\AgenticCommerce\TestData\Command\TestDataCommand;
use Swag\AgenticCommerce\TestData\Seeder\BundleSeeder;
use Swag\AgenticCommerce\TestData\Seeder\CategorySeeder;
use Swag\AgenticCommerce\TestData\Seeder\CategoryTreeIds;
use Swag\AgenticCommerce\TestData\Seeder\DynamicAccessSeeder;
use Swag\AgenticCommerce\TestData\Seeder\FoundationSeeder;
use Swag\AgenticCommerce\TestData\Seeder\MediaSeeder;
use Swag\AgenticCommerce\TestData\Seeder\PayPalSeeder;
use Swag\AgenticCommerce\TestData\Seeder\ProductReferences;
use Swag\AgenticCommerce\TestData\Seeder\ProductSeeder;
use Swag\AgenticCommerce\TestData\Seeder\PromotionSeeder;
use Swag\AgenticCommerce\TestData\Seeder\TestDataTax;
use Swag\AgenticCommerce\TestData\ShopLanguagesLoader;
use Swag\AgenticCommerce\TestData\TestDataEnvironment;
use Swag\AgenticCommerce\Ucp\Adapter\ShopwareCartAdapter;
use Swag\AgenticCommerce\Ucp\Adapter\ShopwareCatalogAdapter;
use Swag\AgenticCommerce\Ucp\Adapter\ShopwareCheckoutAdapter;
use Swag\AgenticCommerce\Ucp\Adapter\ShopwareDiscountAdapter;
use Swag\AgenticCommerce\Ucp\Adapter\ShopwareOrderAdapter;
use Swag\AgenticCommerce\Ucp\Admin\Api\UcpAdminController;
use Swag\AgenticCommerce\Ucp\Admin\Api\UcpSetupController;
use Swag\AgenticCommerce\Ucp\Capability\CartCapability;
use Swag\AgenticCommerce\Ucp\Capability\CatalogCapability;
use Swag\AgenticCommerce\Ucp\Capability\CheckoutCapability;
use Swag\AgenticCommerce\Ucp\Capability\DiscountCapability;
use Swag\AgenticCommerce\Ucp\Capability\IdentityLinkingCapability;
use Swag\AgenticCommerce\Ucp\Capability\OrderCapability;
use Swag\AgenticCommerce\Ucp\Capability\PaymentTokenizationCapability;
use Swag\AgenticCommerce\Ucp\Capability\UcpExtensionAvailability;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutCompletionStoreInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutContinueUrlBuilder;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutContinueUrlBuilderInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutLegalLinkBuilder;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionManager;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutSessionManagerInterface;
use Swag\AgenticCommerce\Ucp\Checkout\CheckoutWebhookUrlGuard;
use Swag\AgenticCommerce\Ucp\Checkout\DoctrineDbalCheckoutCompletionStore;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\AbstractCompletionPaymentApplier;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\AdvertisedPaymentHandlers;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentGate;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\CompletionPaymentProcessor;
use Swag\AgenticCommerce\Ucp\Checkout\Payment\RegisteredHandlerCompletionPayment;
use Swag\AgenticCommerce\Ucp\Config\DoctrineDbalUcpConfigRepository;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigurationResolver;
use Swag\AgenticCommerce\Ucp\Config\SystemConfigLegacyConfigStore;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Customer\GuestCustomerContextProvisioner;
use Swag\AgenticCommerce\Ucp\Customer\GuestCustomerContextProvisionerInterface;
use Swag\AgenticCommerce\Ucp\Embedded\EmbeddedResponseListener;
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
use Swag\AgenticCommerce\Ucp\Identity\CleanupExpiredOAuthTokensTask;
use Swag\AgenticCommerce\Ucp\Identity\CleanupExpiredOAuthTokensTaskHandler;
use Swag\AgenticCommerce\Ucp\Identity\ShopwareIdentityLinkingAdapter;
use Swag\AgenticCommerce\Ucp\Identity\UcpOAuthScopeRegistry;
use Swag\AgenticCommerce\Ucp\Mcp\Api\UcpMcpProxyController;
use Swag\AgenticCommerce\Ucp\Mcp\Routing\StoreApiMcpRouteScopeWhitelist;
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
use Swag\AgenticCommerce\Ucp\Order\WebhookOrderLoader;
use Swag\AgenticCommerce\Ucp\Payment\SalesChannelPaymentMethods;
use Swag\AgenticCommerce\Ucp\Payment\ShopwareOfflinePaymentHandler;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolverCacheInvalidator;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupChannelLoader;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupPreparer;
use Swag\AgenticCommerce\Ucp\Storage\SdkStorageConnectionFactory;
use Swag\AgenticCommerce\Ucp\Test\Api\TestWebhookController;
use Swag\AgenticCommerce\Ucp\Test\WebhookCaptureStore;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\env;
use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;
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

return static function (ContainerConfigurator $container): void {
    // Without a usable SDK this file cannot be loaded at all: the ucp_sdk extension below belongs
    // to a bundle that is not registered, and the service glob reflects on classes implementing
    // SDK interfaces. Registering nothing keeps the shop bootable until Composer has installed it
    // -- see SdkAvailability, and SwagAgenticCommerce::build() for the log entry.
    if (!SdkAvailability::isUsable(\dirname(__DIR__, 3))) {
        return;
    }

    $appUrlHost = parse_url((string) EnvironmentHelper::getVariable('APP_URL', ''), \PHP_URL_HOST);
    $appUrlHost = \is_string($appUrlHost) ? rtrim(strtolower($appUrlHost), '.') : '';
    $allowHttpLocalWebhookOverride = 'prod' !== EnvironmentHelper::getVariable('APP_ENV', 'prod')
        || 'localhost' === $appUrlHost
        || str_ends_with($appUrlHost, '.localhost')
        || '127.0.0.1' === $appUrlHost
        || '::1' === $appUrlHost;

    // `version` is deliberately not passed. An SDK release serves exactly one protocol
    // version and defaults to it, so the only value that could ever be right is the one
    // the SDK already holds -- and passing it is how a plugin comes to name a version its
    // linked SDK no longer serves. The 1.2.x config shipped `version: '2026-04-08'` and did
    // exactly that: `composer update` resolved SDK 0.0.6, which had dropped that version,
    // and the container build failed inside `assets:install` during a Shopware core upgrade.
    // `UcpProtocol::VERSION` still names the release this plugin was written against, for
    // schema URLs and UcpProtocolVersionGuardTest; the composer constraint is what keeps an
    // unreviewed SDK bump away from a shop.
    $container->extension('ucp_sdk', [
        'signature_policy' => 'strict',
        'idempotency_required' => true,
        'profile_fetching_development_mode' => env('bool:default:defaults_bool_false:SWAG_AGENTIC_COMMERCE_UCP_PROFILE_FETCHING_DEVELOPMENT_MODE'),
        'signing_keys' => [
            'auto_generate' => true,
            'default_kid' => 'default',
            'algorithm' => 'ES256',
            'retire_after' => 'P30D',
            'retired_key_retention' => 'P30D',
        ],
        'storage' => [
            'dsn' => env('DATABASE_URL'),
        ],
    ]);

    $services = $container->services();

    $services->defaults()
        ->autowire()
        ->autoconfigure()
        ->private();

    // Replaces the SDK's DSN-only storage connection, which ignores DATABASE_SSL_*; see SdkStorageConnectionFactory.
    $services->set('ucp_sdk.connection', Connection::class)
        ->factory([SdkStorageConnectionFactory::class, 'create'])
        ->args([service(Connection::class)])
        ->tag('kernel.reset', ['method' => 'close']);

    $services->load('Swag\\AgenticCommerce\\', __DIR__.'/../../*')
        ->exclude([
            __DIR__.'/../../Resources',
            // Test-only helpers (issue #53): registered explicitly below, and only outside prod.
            __DIR__.'/../../Ucp/Test',
            __DIR__.'/../../TestData',
            // Registered below under core's service id only.
            __DIR__.'/../../Content/ProductExport/AgenticProductExportDefinition.php',
            // Registered by UpdateProtectionServices, which also runs while the SDK is unusable.
            __DIR__.'/../../UpdateProtection',
            // Registered below once per offline payment method.
            __DIR__.'/../../Ucp/Payment/ShopwareOfflinePaymentHandler.php',
        ]);

    // DAL repositories are bound by service id, not type — named args required.

    $services->set(SalesChannelViewProvider::class)
        ->arg('$salesChannelRepository', service('sales_channel.repository'))
        ->arg('$salesChannelTypeResolver', service(AbstractSalesChannelTypeResolver::class));

    $services->set(SalesChannelTypeResolver::class)
        ->arg('$salesChannelRepository', service('sales_channel.repository'));

    $services->set(SalesChannelDomainResolver::class)
        ->arg('$domainRepository', service('sales_channel_domain.repository'))
        ->arg('$cache', service('cache.object'));

    $services->set(SalesChannelDomainResolverCacheInvalidator::class)
        ->arg('$cache', service('cache.object'))
        ->tag('kernel.event_subscriber');

    // Its own monolog channel, so a shop can keep these counters with one handler entry
    // while the default production setup goes on dropping everything below error.
    // See docs/ucp-version-support.md.
    $services->set(VersionNegotiationCounter::class)
        ->tag('kernel.event_subscriber')
        ->tag('monolog.logger', ['channel' => 'ucp_negotiation']);

    $services->set(SalesChannelBaseUrlResolver::class)
        ->arg('$domainRepository', service('sales_channel_domain.repository'));

    $services->set(WebhookOrderLoader::class)
        ->arg('$orderRepository', service('order.repository'));

    $services->set(FallbackAgenticFileRenderer::class)
        ->arg('$salesChannelRepository', service('sales_channel.repository'));

    $services->set(CheckoutLegalLinkBuilder::class)
        ->arg('$cmsPageRepository', service('cms_page.repository'));

    if (!CoreSalesChannelFileFeature::isAvailableByClass()) {
        $services->set(RemoveLeadingSpacesTwigExtension::class);
    }

    $services->set(ShopwareVersionDetector::class)
        ->arg('$kernelVersion', param('kernel.shopware_version'));

    // Priority < 0 keeps this outside CachedSnippetFinder — see the class docblock.
    $services->set(CountryAgnosticSnippetFinder::class)
        ->decorate(
            'Shopware\\Administration\\Snippet\\SnippetFinder',
            null,
            -100,
            ContainerInterface::IGNORE_ON_INVALID_REFERENCE,
        )
        ->arg('$inner', service('.inner'));

    $services->set(ShopwareCatalogGateway::class)
        ->arg('$productListRoute', service(ProductListRoute::class));

    // Shopware decorable-route aliases.

    $services->alias(SalesChannelContextServiceInterface::class, SalesChannelContextService::class);
    $services->alias(AbstractCartLoadRoute::class, CartLoadRoute::class);
    $services->alias(AbstractCartItemAddRoute::class, CartItemAddRoute::class);
    $services->alias(AbstractCartItemUpdateRoute::class, CartItemUpdateRoute::class);
    $services->alias(AbstractCartItemRemoveRoute::class, CartItemRemoveRoute::class);
    $services->alias(AbstractCartDeleteRoute::class, CartDeleteRoute::class);
    $services->alias(AbstractCartOrderRoute::class, CartOrderRoute::class);
    $services->alias(AbstractRegisterRoute::class, RegisterRoute::class);
    $services->alias(AbstractOrderRoute::class, OrderRoute::class);
    $services->alias(AbstractHandlePaymentMethodRoute::class, HandlePaymentMethodRoute::class);
    $services->alias(AbstractSetPaymentOrderRoute::class, SetPaymentOrderRoute::class);
    $services->alias(AbstractPaymentMethodRoute::class, PaymentMethodRoute::class);
    $services->alias(AbstractContextSwitchRoute::class, ContextSwitchRoute::class);
    $services->alias(AbstractCountryRoute::class, CountryRoute::class);
    $services->alias(AbstractProductSearchRoute::class, ProductSearchRoute::class);
    $services->alias(AbstractProductDetailRoute::class, ProductDetailRoute::class);
    $services->alias(AbstractProductListRoute::class, ProductListRoute::class);

    // SDK adapter and capability bindings.

    $services->alias(CheckoutCompletionStoreInterface::class, DoctrineDbalCheckoutCompletionStore::class);
    $services->alias(CheckoutContinueUrlBuilderInterface::class, CheckoutContinueUrlBuilder::class);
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

    // Scheduled tasks.
    $services->set(CleanupExpiredOAuthTokensTask::class)
        ->tag('shopware.scheduled.task');

    // The handler needs the DAL repository wired by service id (not autowirable by type).
    $services->set(CleanupExpiredOAuthTokensTaskHandler::class)
        ->arg('$scheduledTaskRepository', service('scheduled_task.repository'));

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

    $services->set(StoreApiMcpRouteScopeWhitelist::class)
        ->tag('shopware.route_scope_whitelist');

    // Public controllers.

    $services->set(UcpMcpProxyController::class)
        ->arg('$salesChannelRepository', service('sales_channel.repository'))
        ->tag('controller.service_arguments');

    $services->set(UcpAdminController::class)
        ->arg('$allowHttpLocalWebhookOverride', $allowHttpLocalWebhookOverride)
        ->tag('controller.service_arguments');

    $services->set(UcpSetupController::class)
        ->tag('controller.service_arguments');

    $services->set(UcpSetupChannelLoader::class)
        ->arg('$salesChannelRepository', service('sales_channel.repository'));

    $services->set(UcpSetupPreparer::class)
        ->arg('$logger', service('logger')->nullOnInvalid());

    $services->set(FallbackAgenticFileController::class)
        ->tag('controller.service_arguments');

    $services->set(ApiCatalogController::class)
        ->tag('controller.service_arguments');

    // ── Test-only helpers (issue #53) ─────────────────────────────────────────
    // Registered only outside prod so the webhook-capture endpoint and its capture/write store
    // never enter the production service graph. The matching test route
    // is gated the same way in routes.php. Their feature flags + runtime guards remain as
    // defense-in-depth.
    if ('prod' !== EnvironmentHelper::getVariable('APP_ENV', 'prod')) {
        // src/Ucp/Test is not in the release zip; skip it when absent. Checked on disk, because
        // after an update from a Composer install the shop's class map still names these files.
        if (is_file(__DIR__.'/../../Ucp/Test/Api/TestWebhookController.php')) {
            $services->set(WebhookCaptureStore::class)
                ->arg('$projectDir', param('kernel.project_dir'));

            $services->set(TestWebhookController::class)
                ->arg('$appEnv', param('kernel.environment'))
                ->arg('$testCaptureEnabled', env('bool:default:defaults_bool_false:SWAG_AGENTIC_COMMERCE_TEST_CAPTURE'))
                ->tag('controller.service_arguments');
        }

        $services->set(TestDataEnvironment::class)
            ->arg('$activePlugins', param('kernel.active_plugins'))
            ->arg('$definitionRegistry', service(DefinitionInstanceRegistry::class))
            // Absent before Shopware 6.7.7, where no product type (and so no bundle) exists.
            ->arg('$productTypeRegistry', service('Shopware\\Core\\Content\\Product\\ProductTypeRegistry')->nullOnInvalid());

        $services->set(TestDataTax::class)
            ->arg('$taxRepository', service('tax.repository'));

        $services->set(ShopLanguagesLoader::class)
            ->arg('$languageRepository', service('language.repository'));

        $services->set(CategoryTreeIds::class)
            ->arg('$salesChannelRepository', service('sales_channel.repository'));

        $services->set(ProductReferences::class)
            ->arg('$manufacturerRepository', service('product_manufacturer.repository'))
            ->arg('$unitRepository', service('unit.repository'))
            ->arg('$deliveryTimeRepository', service('delivery_time.repository'))
            ->arg('$tax', service(TestDataTax::class))
            ->arg('$shopLanguagesLoader', service(ShopLanguagesLoader::class))
            ->arg('$categoryTreeIds', service(CategoryTreeIds::class));

        $services->set(CatalogueSource::class)
            ->arg('$httpClient', inline_service(Client::class))
            ->arg('$cacheDirectory', '%kernel.cache_dir%/swag_agentic_commerce/test-data');

        $services->set(ProductPicker::class);

        $services->set(FoundationSeeder::class)
            ->arg('$ruleRepository', service('rule.repository'))
            ->arg('$propertyGroupRepository', service('property_group.repository'))
            ->arg('$customFieldSetRepository', service('custom_field_set.repository'))
            ->arg('$shopLanguagesLoader', service(ShopLanguagesLoader::class))
            ->arg('$systemConfigService', service(SystemConfigService::class));

        $services->set(MediaSeeder::class)
            ->arg('$mediaRepository', service('media.repository'))
            ->arg('$mediaFolderRepository', service('media_folder.repository'))
            ->arg('$mediaService', service(MediaService::class))
            ->arg('$shopLanguagesLoader', service(ShopLanguagesLoader::class));

        $services->set(CategorySeeder::class)
            ->arg('$categoryRepository', service('category.repository'))
            ->arg('$categoryTreeIds', service(CategoryTreeIds::class))
            ->arg('$shopLanguagesLoader', service(ShopLanguagesLoader::class));

        $services->set(ProductSeeder::class)
            ->arg('$productRepository', service('product.repository'))
            ->arg('$productReferences', service(ProductReferences::class));

        $services->set(DynamicAccessSeeder::class)
            ->arg('$productRepository', service('product.repository'))
            ->arg('$ruleRepository', service('rule.repository'))
            ->arg('$productReferences', service(ProductReferences::class))
            ->arg('$environment', service(TestDataEnvironment::class));

        $services->set(BundleSeeder::class)
            ->arg('$productRepository', service('product.repository'))
            ->arg('$productReferences', service(ProductReferences::class))
            ->arg('$environment', service(TestDataEnvironment::class));

        $services->set(PromotionSeeder::class)
            ->arg('$promotionRepository', service('promotion.repository'))
            ->arg('$ruleRepository', service('rule.repository'));

        $services->set(PayPalSeeder::class)
            ->arg('$paymentMethodRepository', service('payment_method.repository'))
            ->arg('$salesChannelRepository', service('sales_channel.repository'))
            ->arg('$salesChannelPaymentMethodRepository', service('sales_channel_payment_method.repository'))
            ->arg('$systemConfigService', service(SystemConfigService::class))
            ->arg('$environment', service(TestDataEnvironment::class));

        // Creation order; the command removes in reverse, so each group may reference the ones before it.
        $services->set(TestDataCommand::class)
            ->arg('$seeders', [
                service(FoundationSeeder::class),
                service(MediaSeeder::class),
                service(CategorySeeder::class),
                service(ProductSeeder::class),
                service(DynamicAccessSeeder::class),
                service(BundleSeeder::class),
                service(PromotionSeeder::class),
                service(PayPalSeeder::class),
            ])
            ->arg('$appEnv', param('kernel.environment'));
    }

    // Config layer.

    $services->set(DoctrineDbalUcpConfigRepository::class)
        ->arg('$allowHttpLocalWebhookOverride', $allowHttpLocalWebhookOverride);

    $services->set(UcpConfigService::class)
        ->arg('$allowHttpLocalWebhookOverride', $allowHttpLocalWebhookOverride)
        ->arg('$salesChannelTypeResolver', service(AbstractSalesChannelTypeResolver::class))
        // An allowlist edit reaches a running messenger worker only through a new container, so
        // ask the workers to stop: the same signal PluginLifecycleService raises after an install.
        ->arg('$restartSignalCachePool', service('cache.messenger.restart_workers_signal')->nullOnInvalid());

    // Feeds the shop's per-channel/global UCP allowlists into the SDK's URL-safety
    // validator; ReplaceSdkUrlSafetyValidatorPass swaps the SDK definition to this factory.
    $services->set(ConfiguredUrlSafetyValidatorFactory::class)
        ->arg('$profileFetchingDevelopmentMode', env('bool:default:defaults_bool_false:SWAG_AGENTIC_COMMERCE_UCP_PROFILE_FETCHING_DEVELOPMENT_MODE'))
        ->arg('$logger', service('logger')->nullOnInvalid());

    $services->alias(AbstractSalesChannelTypeResolver::class, SalesChannelTypeResolver::class);
    $services->alias(UcpConfigRepositoryInterface::class, DoctrineDbalUcpConfigRepository::class);
    $services->alias(LegacyConfigStoreInterface::class, SystemConfigLegacyConfigStore::class);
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
    // Fetched from the container by the plugin's activate()/update() hooks.
    $services->alias(AgenticFilesCoreBridgeInterface::class, CoreSalesChannelFileBridge::class)->public();

    // Event listeners.

    $services->set(EmbeddedResponseListener::class)
        ->tag('kernel.event_listener', ['event' => 'kernel.request', 'method' => 'onKernelRequest', 'priority' => 10000])
        ->tag('kernel.event_listener', ['event' => 'kernel.response', 'method' => 'onKernelResponse', 'priority' => -1024]);

    // ── Product export: entity definition override ────────────────────────────

    // Replace core ProductExportDefinition with our subclass that adds the `provider` field.
    $services->set(ProductExportDefinition::class, AgenticProductExportDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(AgenticProductExportHydrator::class)
        ->public()
        ->arg('$container', service('service_container'));

    // ── Product export: providers ─────────────────────────────────────────────

    $services->set(AgenticCommerceProductExportProviderRegistry::class)
        ->arg('$providers', tagged_iterator('swag_agentic_commerce.product_export.provider'));

    $services->set(OpenAiProductExportProvider::class)
        ->arg('$salesChannelRepository', service('sales_channel.repository'))
        ->tag('swag_agentic_commerce.product_export.provider');

    $services->set(GoogleProductExportProvider::class)
        ->arg('$salesChannelRepository', service('sales_channel.repository'))
        ->tag('swag_agentic_commerce.product_export.provider');

    $services->set(MetaProductExportProvider::class)
        ->tag('swag_agentic_commerce.product_export.provider');

    // ── Product export: essential characteristics & measurements ─────────────

    $services->set(EssentialCharacteristicsResolver::class)
        ->arg('$customFieldRepository', service('custom_field.repository'));

    $services->set(ProductMeasurementsResolver::class);

    $services->set(AgenticProductExportExtension::class);

    // ── Product export: renderer decorator ───────────────────────────────────

    $services->set(JsonlAwareProductExportRenderer::class)
        ->decorate('Shopware\\Core\\Content\\ProductExport\\Service\\ProductExportRenderer')
        ->arg('$inner', service('.inner'));

    $services->set(ValidatingProductExportFileHandler::class)
        ->decorate('Shopware\\Core\\Content\\ProductExport\\Service\\ProductExportFileHandler')
        ->args([
            service('.inner'),
            service('shopware.filesystem.private'),
            service('product_export.repository'),
            service('Shopware\\Core\\Content\\ProductExport\\Service\\ProductExportValidator'),
            service('logger'),
            param('product_export.directory'),
        ]);

    // ── Product export: subscribers ───────────────────────────────────────────

    $services->set(AgenticCommerceProductExportCriteriaSubscriber::class);

    $services->set(AgenticCommerceProductExportProviderContextSubscriber::class);

    $services->set(JsonlContentTypeSubscriber::class);

    // ── Product export: validators ────────────────────────────────────────────

    $services->set(JsonlRowParser::class);

    $services->set(OpenAiProductExportValidator::class)
        ->tag('shopware.product_export.validator');

    $services->set(GoogleProductExportValidator::class)
        ->tag('shopware.product_export.validator');

    $services->set(MetaProductExportValidator::class)
        ->tag('shopware.product_export.validator');

    // ── Tracking: entity definitions (plugin-owned until SW 6.7.10+) ─────────

    $services->set(SalesChannelTrackingOrderDefinition::class)
        ->tag('shopware.entity.definition', ['entity' => 'sales_channel_tracking_order']);

    $services->set(SalesChannelTrackingCustomerDefinition::class)
        ->tag('shopware.entity.definition', ['entity' => 'sales_channel_tracking_customer']);

    // ── Tracking: entity extensions ───────────────────────────────────────────

    $services->set(OrderSalesChannelTrackingExtension::class)
        ->tag('shopware.entity.extension');

    $services->set(CustomerSalesChannelTrackingExtension::class)
        ->tag('shopware.entity.extension');

    $services->set(SalesChannelProductExportTrackingExtension::class)
        ->tag('shopware.entity.extension');

    // ── Tracking: listener ───────────────────────────────────────────────────

    $services->set(SalesChannelTrackingListener::class)
        ->arg('$salesChannelRepository', service('sales_channel.repository'))
        ->arg('$salesChannelTrackingOrderRepository', service('sales_channel_tracking_order.repository'))
        ->arg('$salesChannelTrackingCustomerRepository', service('sales_channel_tracking_customer.repository'))
        ->arg('$cache', service('cache.object'));

    // ── Sales channel type protection subscriber ──────────────────────────────

    $services->set(AgenticCommerceSalesChannelTypeProtectionSubscriber::class)
        ->tag('kernel.event_subscriber');

    // ── CompatConfigReader: works around libxml2 2.13+ rejection of the 6.5 XSD ─
    //
    // Registered unconditionally so the compiled DI container stays deterministic
    // (a hard requirement for SaaS's cacheable container). CompatConfigReader
    // decides at runtime which schema to use: the bundled 6.5-compat copy on 6.5,
    // or core's real, current schema on 6.6+ (so newer core config such as
    // basicInformation.xml — which adds <subtitle> in 6.7 — validates correctly).

    $services->set(ConfigReader::class, CompatConfigReader::class)
        ->public();
};
