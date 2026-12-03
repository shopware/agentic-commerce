<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Command;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Attribute\AsCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyDeleteCommand;

/**
 * Sales-channel-aware run of the SDK's {@see SigningKeyDeleteCommand}.
 *
 * @internal
 */
#[AsCommand(
    name: 'ucp:signing-keys:delete',
    description: 'Permanently delete a UCP signing key for a sales channel.',
)]
#[Package('framework')]
final class UcpSigningKeyDeleteCommand extends AbstractSalesChannelSigningKeyCommand
{
    public function __construct(SalesChannelResolver $salesChannelResolver, SigningKeyDeleteCommand $sdkCommand)
    {
        parent::__construct($salesChannelResolver, $sdkCommand);
    }
}
