<?php

declare(strict_types=1);

// Keeps the code that does not compile against SDK v1 yet out of the analysis; see
// src/Resources/config/sdk_v1_pending.php. Excluded from analysis only, so it is still scanned
// and the rest of the plugin can reference its classes.
$pending = require __DIR__.'/src/Resources/config/sdk_v1_pending.php';

return [
    'parameters' => [
        'excludePaths' => [
            'analyse' => array_map(
                static fn (string $path): string => __DIR__.'/'.$path,
                [...$pending['src'], ...$pending['tests']],
            ),
        ],
    ],
];
