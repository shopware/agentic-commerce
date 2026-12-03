<?php

declare(strict_types=1);

/*
 * Code that does not compile against UCP PHP SDK v1 yet, and is therefore kept out of the
 * service container (services.php), static analysis (phpstan-sdk-v1-pending.php) and the unit
 * suite (the matching <exclude> entries in phpunit.xml.dist) on the SDK v1 integration branch.
 *
 * Each migration PR ports a slice to v1 and removes its paths here. The branch merges to main
 * only once both lists are empty and this file, its consumers and the parked wiring in
 * services_sdk_v1_pending.php are deleted.
 *
 * The lists were taken from PHPStan: every file with an error against SDK v1 that it does not
 * have against 0.0.10. tests/Functional is not analysed, so its UCP flow tests are listed by
 * directory.
 *
 * Paths are relative to the plugin root.
 */
return [
    'src' => [
        'src/Resources/config/services_sdk_v1_pending.php',
        'src/Ucp/Adapter/ShopwareCheckoutAdapter.php',
        'src/Ucp/Adapter/ShopwareOrderAdapter.php',
        'src/Ucp/Capability/CapabilityGuard.php',
        'src/Ucp/Capability/CheckoutCapability.php',
        'src/Ucp/Capability/IdentityLinkingCapability.php',
        'src/Ucp/Capability/OrderCapability.php',
        'src/Ucp/Capability/PaymentTokenizationCapability.php',
        'src/Ucp/Checkout/CheckoutCompleter.php',
        'src/Ucp/Checkout/CheckoutGuestAddressPayloadResolver.php',
        'src/Ucp/Checkout/CheckoutLegalLinkBuilder.php',
        'src/Ucp/Checkout/CheckoutSessionManager.php',
        'src/Ucp/Checkout/CheckoutSessionManagerInterface.php',
        'src/Ucp/Checkout/CheckoutSessionStore.php',
        'src/Ucp/Checkout/CheckoutWebhookUrlGuard.php',
        'src/Ucp/Checkout/OrderPermalinkBuilder.php',
        'src/Ucp/Checkout/Payment/AbstractCompletionPaymentApplier.php',
        'src/Ucp/Checkout/Payment/AdvertisedPaymentHandlers.php',
        'src/Ucp/Checkout/Payment/CheckoutPaymentSelector.php',
        'src/Ucp/Checkout/Payment/CompletionPaymentGate.php',
        'src/Ucp/Checkout/Payment/CompletionPaymentProcessor.php',
        'src/Ucp/Checkout/Payment/CompletionPaymentResult.php',
        'src/Ucp/Checkout/Payment/PaymentFailedMessage.php',
        'src/Ucp/Checkout/Payment/PlacedOrderPaymentMethodGate.php',
        'src/Ucp/Checkout/Payment/RegisteredHandlerCompletionPayment.php',
        'src/Ucp/Checkout/Payment/RegisteredHandlerPaymentMethodResolver.php',
        'src/Ucp/Customer/GuestCustomerAddressResolver.php',
        'src/Ucp/Customer/GuestCustomerContextProvisioner.php',
        'src/Ucp/Customer/GuestCustomerContextProvisionerInterface.php',
        'src/Ucp/Embedded/ShopwareEmbeddedPageRenderer.php',
        'src/Ucp/Gateway/OrderGatewayInterface.php',
        'src/Ucp/Gateway/OrderPaymentGatewayInterface.php',
        'src/Ucp/Gateway/ShopwareDataMapper.php',
        'src/Ucp/Gateway/ShopwareDataMapperInterface.php',
        'src/Ucp/Gateway/ShopwareOrderGateway.php',
        'src/Ucp/Gateway/ShopwareOrderPaymentGateway.php',
        'src/Ucp/Identity/OAuthClientBindingValidator.php',
        'src/Ucp/Identity/ShopwareIdentityLinkingAdapter.php',
        'src/Ucp/Identity/UcpOAuthScopeRegistry.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCancelTool.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCompleteTool.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCompletionPayment.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCompletionPaymentCheck.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCompletionPreview.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCreateTool.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutGetTool.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutUpdateTool.php',
        'src/Ucp/Mcp/Tool/UcpOrderGetTool.php',
        'src/Ucp/Negotiation/AdvertisedPaymentHandlerNegotiator.php',
        'src/Ucp/Order/OrderStateSubscriber.php',
        'src/Ucp/Payment/ShopwareOfflinePaymentHandler.php',
        'src/Ucp/Profile/OfflinePaymentHandlerProfileContributor.php',
    ],
    'tests' => [
        'tests/Functional/Ucp',
        'tests/Unit/AdvertisedPaymentHandlerNegotiatorTest.php',
        'tests/Unit/AdvertisedPaymentHandlersTest.php',
        'tests/Unit/BuildsPlacedOrderPaymentMethodGate.php',
        'tests/Unit/CheckoutCompleterTest.php',
        'tests/Unit/CheckoutGuestAddressPayloadResolverTest.php',
        'tests/Unit/CheckoutLegalLinkBuilderTest.php',
        'tests/Unit/CheckoutPaymentSelectorTest.php',
        'tests/Unit/CheckoutSessionManagerTest.php',
        'tests/Unit/CheckoutWebhookUrlGuardTest.php',
        'tests/Unit/CompletionPaymentExceptionTest.php',
        'tests/Unit/CompletionPaymentGateTest.php',
        'tests/Unit/CompletionPaymentProcessorTest.php',
        'tests/Unit/CompletionPaymentResultTest.php',
        'tests/Unit/GuestCustomerAddressResolverTest.php',
        'tests/Unit/GuestCustomerContextProvisionerTest.php',
        'tests/Unit/OAuthClientBindingValidatorTest.php',
        'tests/Unit/OfflinePaymentHandlerProfileContributorTest.php',
        'tests/Unit/OrderPermalinkBuilderTest.php',
        'tests/Unit/OrderStateSubscriberTest.php',
        'tests/Unit/PlacedOrderPaymentMethodGateTest.php',
        'tests/Unit/RecordingProfileBuilder.php',
        'tests/Unit/RegisteredHandlerCompletionPaymentTest.php',
        'tests/Unit/RegisteredHandlerPaymentMethodResolverTest.php',
        'tests/Unit/ShopwareCheckoutAdapterTest.php',
        'tests/Unit/ShopwareDataMapperTest.php',
        'tests/Unit/ShopwareEmbeddedPageRendererTest.php',
        'tests/Unit/ShopwareIdentityLinkingAdapterTest.php',
        'tests/Unit/ShopwareOfflinePaymentHandlerTest.php',
        'tests/Unit/ShopwareOrderGatewayTest.php',
        'tests/Unit/ShopwareOrderPaymentGatewayTest.php',
        'tests/Unit/UcpCheckoutCompletionPaymentCheckTest.php',
        'tests/Unit/UcpCheckoutCompletionPaymentTest.php',
        'tests/Unit/UcpCheckoutCompletionPreviewTest.php',
        'tests/Unit/UcpExtensionCapabilityTest.php',
        'tests/Unit/UcpMcpCheckoutToolContractTest.php',
        'tests/Unit/UcpOAuthScopeRegistryTest.php',
        'tests/Unit/UcpResponseSchemaTest.php',
    ],
];
