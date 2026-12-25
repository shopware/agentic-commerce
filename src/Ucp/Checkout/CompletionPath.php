<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Checkout;

use Shopware\Core\Framework\Log\Package;

/** @internal */
#[Package('checkout')]
enum CompletionPath: string
{
    case Agent = 'ucp_complete';
    case Handoff = 'handoff';
}
