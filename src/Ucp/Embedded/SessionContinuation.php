<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Embedded;

use Shopware\Core\Framework\Log\Package;
use Ucp\Sdk\Domain\Common\EmbeddedSession;

/**
 * Where a cart or checkout session continues: its `continue_url`, and the embedded binding when the
 * host may load that URL in an embedded context. A session without a binding is redirect-only.
 *
 * @internal
 */
#[Package('checkout')]
final class SessionContinuation
{
    public function __construct(
        public readonly ?string $continueUrl,
        public readonly ?EmbeddedSession $embedded = null,
    ) {
    }
}
