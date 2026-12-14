<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Setup;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
enum UcpSetupStatus
{
    /** UCP off and every stored setting still a default: gets the `ucp:setup` payload. */
    case Untuned;

    /** UCP off with settings the merchant changed: only switched on, the settings are kept. */
    case TunedInactive;

    case Active;
}
