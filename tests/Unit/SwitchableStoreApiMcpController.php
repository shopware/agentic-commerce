<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

/**
 * Stands in for a core controller with the switch, so the tests do not depend on the installed core.
 *
 * @internal
 */
final class SwitchableStoreApiMcpController
{
    public const CONFIG_KEY_ENABLED = 'core.mcp.storeApiEnabled';
}
