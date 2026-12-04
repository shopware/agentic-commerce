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
        'src/Ucp/Adapter/ShopwareOrderAdapter.php',
        'src/Ucp/Capability/CapabilityGuard.php',
        'src/Ucp/Capability/OrderCapability.php',
        'src/Ucp/Checkout/CheckoutWebhookUrlGuard.php',
        'src/Ucp/Embedded/ShopwareEmbeddedPageRenderer.php',
        'src/Ucp/Gateway/ShopwareDataMapper.php',
        'src/Ucp/Gateway/ShopwareDataMapperInterface.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCancelTool.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCompleteTool.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCompletionPayment.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCompletionPaymentCheck.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCompletionPreview.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutCreateTool.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutGetTool.php',
        'src/Ucp/Mcp/Tool/UcpCheckoutUpdateTool.php',
        'src/Ucp/Mcp/Tool/UcpOrderGetTool.php',
        'src/Ucp/Order/OrderPlacedSubscriber.php',
        'src/Ucp/Order/OrderStateSubscriber.php',
        'src/Ucp/Order/OrderWebhookEmitter.php',
        'src/Ucp/Order/OrderWebhookMessage.php',
        'src/Ucp/Order/OrderWebhookMessageHandler.php',
        'src/Ucp/Order/WebhookOrderLoader.php',
    ],
    'tests' => [
        'tests/Functional/Ucp',
        'tests/Unit/BuildsOrderWebhookEmitter.php',
        'tests/Unit/CheckoutWebhookUrlGuardTest.php',
        'tests/Unit/OrderPlacedSubscriberTest.php',
        'tests/Unit/OrderStateSubscriberTest.php',
        'tests/Unit/OrderWebhookEmitterTest.php',
        'tests/Unit/OrderWebhookMessageHandlerTest.php',
        'tests/Unit/ShopwareDataMapperTest.php',
        'tests/Unit/ShopwareEmbeddedPageRendererTest.php',
        'tests/Unit/UcpCheckoutCompletionPaymentCheckTest.php',
        'tests/Unit/UcpCheckoutCompletionPaymentTest.php',
        'tests/Unit/UcpCheckoutCompletionPreviewTest.php',
        'tests/Unit/UcpExtensionCapabilityTest.php',
        'tests/Unit/UcpMcpCheckoutToolContractTest.php',
        'tests/Unit/UcpResponseSchemaTest.php',
    ],
];
