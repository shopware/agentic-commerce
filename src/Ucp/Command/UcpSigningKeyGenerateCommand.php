<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Command;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Attribute\AsCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyGenerateCommand;

/**
 * Sales-channel-aware run of the SDK's {@see SigningKeyGenerateCommand}.
 *
 * @internal
 */
#[AsCommand(
    name: 'ucp:signing-keys:generate',
    description: 'Generate and store a UCP signing key for a sales channel.',
)]
#[Package('framework')]
final class UcpSigningKeyGenerateCommand extends AbstractSalesChannelSigningKeyCommand
{
    public function __construct(SalesChannelResolver $salesChannelResolver, SigningKeyGenerateCommand $sdkCommand)
    {
        parent::__construct($salesChannelResolver, $sdkCommand);
    }
}
