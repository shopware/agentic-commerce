<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Command;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Attribute\AsCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyRetireCommand;

/**
 * Sales-channel-aware run of the SDK's {@see SigningKeyRetireCommand}.
 *
 * @internal
 */
#[AsCommand(
    name: 'ucp:signing-keys:retire',
    description: 'Retire a UCP signing key for a sales channel, published for a grace window and no longer used to sign.',
)]
#[Package('framework')]
final class UcpSigningKeyRetireCommand extends AbstractSalesChannelSigningKeyCommand
{
    public function __construct(SalesChannelResolver $salesChannelResolver, SigningKeyRetireCommand $sdkCommand)
    {
        parent::__construct($salesChannelResolver, $sdkCommand);
    }
}
