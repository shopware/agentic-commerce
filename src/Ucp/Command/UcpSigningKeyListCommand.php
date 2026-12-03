<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Command;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Attribute\AsCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyListCommand;

/**
 * Sales-channel-aware run of the SDK's {@see SigningKeyListCommand}.
 *
 * @internal
 */
#[AsCommand(
    name: 'ucp:signing-keys:list',
    description: 'List managed UCP signing keys for a sales channel.',
)]
#[Package('framework')]
final class UcpSigningKeyListCommand extends AbstractSalesChannelSigningKeyCommand
{
    public function __construct(SalesChannelResolver $salesChannelResolver, SigningKeyListCommand $sdkCommand)
    {
        parent::__construct($salesChannelResolver, $sdkCommand);
    }
}
