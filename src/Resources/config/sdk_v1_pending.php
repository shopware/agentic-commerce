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
        'src/Ucp/Embedded/ShopwareEmbeddedPageRenderer.php',
    ],
    'tests' => [
        'tests/Functional/Ucp',
        'tests/Unit/ShopwareEmbeddedPageRendererTest.php',
        'tests/Unit/UcpExtensionCapabilityTest.php',
    ],
];
