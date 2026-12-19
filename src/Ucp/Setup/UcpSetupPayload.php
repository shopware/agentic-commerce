<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Setup;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Capability\UcpCapabilityCatalog;
use Ucp\Sdk\Enum\PlatformPolicy;

/**
 * The config `ucp:setup` writes, shared with the setup wizard so both enable UCP with the same defaults.
 *
 * @internal
 */
#[Package('framework')]
final class UcpSetupPayload
{
    /**
     * @param list<string> $agentHosts
     * @param list<string> $domainHosts
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException for an unknown capability key
     */
    public static function build(bool $dev, array $agentHosts, array $domainHosts, mixed $capabilities): array
    {
        $payload = [
            'active' => true,
            'idempotencyRequired' => true,
            // Written so that a channel without stored settings does not start on `all`: setup
            // writes the lists that decide who may talk to the channel.
            'platformPolicy' => PlatformPolicy::Listed->value,
        ];

        if ($dev) {
            // The shop's own hosts so it can act as its own agent, plus localhost for a profile
            // served from a local process. All three lists: the SDK checks one host against each.
            $hosts = array_values(array_unique(['localhost', ...$domainHosts, ...$agentHosts]));
            $payload['signaturePolicy'] = 'log';
            $payload['platformAllowlist'] = $hosts;
            $payload['agentAllowlist'] = $hosts;
            $payload['remoteProfileAllowlist'] = $hosts;
        } else {
            // Written even when empty: saveConfig() merges over the stored config, so omitting a
            // list would carry an earlier `--dev` run's hosts into a production setup. An empty
            // remoteProfileAllowlist matters most -- a stale one overrides the others entirely.
            $hosts = array_values(array_unique($agentHosts));
            $payload['signaturePolicy'] = 'strict';
            $payload['platformAllowlist'] = $hosts;
            $payload['agentAllowlist'] = $hosts;
            $payload['remoteProfileAllowlist'] = $hosts;
        }

        if (\is_string($capabilities) && '' !== trim($capabilities)) {
            $keys = array_values(array_filter(array_map('trim', explode(',', $capabilities))));
            $unknown = array_diff($keys, UcpCapabilityCatalog::allConfigKeys());
            if ([] !== $unknown) {
                throw new \InvalidArgumentException(\sprintf('Unknown capability key(s) %s; known keys are %s.', implode(', ', $unknown), implode(', ', UcpCapabilityCatalog::allConfigKeys())));
            }

            $payload['enabledCapabilities'] = $keys;
        }

        return $payload;
    }
}
