<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Embedded;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
final class IssuedEmbeddedAuthToken
{
    public function __construct(
        public readonly string $token,
        public readonly int $expiresAt,
    ) {
    }
}
