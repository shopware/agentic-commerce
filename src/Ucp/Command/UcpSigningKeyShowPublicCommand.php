<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Command;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Attribute\AsCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyShowPublicCommand;

/**
 * Sales-channel-aware run of the SDK's {@see SigningKeyShowPublicCommand}.
 *
 * @internal
 */
#[AsCommand(
    name: 'ucp:signing-keys:show-public',
    description: 'Show the public UCP signing keys published in discovery for a sales channel.',
)]
#[Package('framework')]
final class UcpSigningKeyShowPublicCommand extends AbstractSalesChannelSigningKeyCommand
{
    public function __construct(SalesChannelResolver $salesChannelResolver, SigningKeyShowPublicCommand $sdkCommand)
    {
        parent::__construct($salesChannelResolver, $sdkCommand);
    }
}
