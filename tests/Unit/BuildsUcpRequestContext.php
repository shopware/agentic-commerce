<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Http\HttpRequest;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\RequestContext;
use Ucp\Sdk\Protocol\Version\V20260825\ProtocolPack;

/**
 * A request context of the primary protocol version for the given sales channel, which is the tenant.
 *
 * @internal
 */
trait BuildsUcpRequestContext
{
    private static function ucpRequestContext(?string $salesChannelId = 'sales-channel-id'): RequestContext
    {
        $config = RuntimeConfig::builder('https://shop.test');

        return (new RequestContext(
            Transport::Rest,
            new HttpRequest('POST', 'https://shop.test/ucp/2026-08-25/checkout-sessions'),
            null === $salesChannelId ? $config->build() : $config->withTenantId($salesChannelId)->build(),
            'request-id',
        ))->withPack(new ProtocolPack());
    }
}
