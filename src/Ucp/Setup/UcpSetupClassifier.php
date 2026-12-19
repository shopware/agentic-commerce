<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Setup;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;

/**
 * Decides which channels the setup wizard may give the `ucp:setup` defaults, and which notes it shows.
 *
 * @internal
 */
#[Package('framework')]
final class UcpSetupClassifier
{
    public const HINT_EXISTING_SETTINGS_KEPT = 'existing_settings_kept';
    public const HINT_SALES_CHANNEL_INACTIVE = 'sales_channel_inactive';
    public const HINT_MAINTENANCE_MODE = 'maintenance_mode';
    public const HINT_NO_STOREFRONT_DOMAIN = 'no_storefront_domain';
    public const HINT_PATH_PREFIXED_DOMAIN = 'path_prefixed_domain';

    /**
     * `platformPolicy` reads `all` for a channel never configured but `listed` once stored, so it
     * cannot tell tuned from untouched.
     *
     * @var list<string>
     */
    private const NOT_COMPARED = ['active', 'ucpVersion', 'platformPolicy'];

    public static function classify(UcpConfig $config): UcpSetupStatus
    {
        if ($config->active) {
            return UcpSetupStatus::Active;
        }

        $defaults = UcpConfig::fromArray([])->toArray();
        foreach ($config->toArray() as $key => $value) {
            if (\in_array($key, self::NOT_COMPARED, true)) {
                continue;
            }

            if (!self::sameValue($value, $defaults[$key] ?? null)) {
                return UcpSetupStatus::TunedInactive;
            }
        }

        return UcpSetupStatus::Untuned;
    }

    /**
     * Notes on the channel itself; the domain notes come from the validator once UCP is active.
     *
     * @return list<array{severity: string, code: string}>
     */
    public static function channelHints(UcpSetupChannel $channel, UcpSetupStatus $status): array
    {
        $hints = [];
        if (UcpSetupStatus::TunedInactive === $status) {
            $hints[] = ['severity' => 'info', 'code' => self::HINT_EXISTING_SETTINGS_KEPT];
        }
        if (!$channel->active) {
            $hints[] = ['severity' => 'info', 'code' => self::HINT_SALES_CHANNEL_INACTIVE];
        }
        if ($channel->maintenance) {
            $hints[] = ['severity' => 'warning', 'code' => self::HINT_MAINTENANCE_MODE];
        }

        return $hints;
    }

    /**
     * Uses the codes UcpConfigValidator reports for the same domains after activation.
     *
     * @return list<array{severity: string, code: string}>
     */
    public static function domainHints(UcpSetupChannel $channel): array
    {
        if ([] === $channel->domains) {
            return [['severity' => 'warning', 'code' => self::HINT_NO_STOREFRONT_DOMAIN]];
        }

        foreach ($channel->domains as $domain) {
            if ('' === rtrim((string) parse_url($domain['url'], \PHP_URL_PATH), '/')) {
                return [];
            }
        }

        return [['severity' => 'warning', 'code' => self::HINT_PATH_PREFIXED_DOMAIN]];
    }

    private static function sameValue(mixed $value, mixed $default): bool
    {
        if (\is_array($value) && \is_array($default)) {
            // Capability lists are stored in the order they were ticked.
            sort($value);
            sort($default);
        }

        return $value === $default;
    }
}
