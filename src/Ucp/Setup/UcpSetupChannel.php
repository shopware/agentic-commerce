<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Setup;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class UcpSetupChannel
{
    /**
     * @param list<array{url: string}> $domains in the shape UcpConfigValidator::validate() reads
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly bool $active,
        public readonly bool $maintenance,
        public readonly array $domains,
    ) {
    }
}
