<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Config\Validation;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Capability\UcpCapabilityCatalog;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainView;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelView;

/**
 * Health checks for a sales channel's UCP configuration.
 *
 * This is deliberately a pure function of its inputs — the config, the channel's
 * signing keys, its storefront domains and the URLs other channels claim — so it is
 * trivially testable and has no I/O. The command layer gathers those inputs and
 * renders the findings.
 *
 * It complements (does not duplicate) the schema validation in
 * {@see UcpConfig::fromArray()}: that rejects malformed values at save time,
 * while this surfaces the *state and cross-field readiness* problems save cannot
 * see — weak-but-valid settings, missing keys, "exposed but nothing works", and
 * unresolvable discovery domains. Findings for an inactive channel are advisory
 * (INFO) because nothing is exposed yet.
 *
 * @phpstan-type OtherChannel array{id: string, name: string, profileDomain: string|null, domainUrls: list<string>}
 *
 * @internal
 */
#[Package('framework')]
class UcpConfigValidator
{
    public const KEY_EXPIRY_WARNING_DAYS = 14;

    /**
     * The URLs every sales channel but the validated one claims, for {@see validate()}.
     *
     * @param list<SalesChannelView> $channels
     * @param array<string, string>  $profileDomains profile domain by sales channel id
     *
     * @return list<OtherChannel>
     */
    public static function otherChannels(string $salesChannelId, array $channels, array $profileDomains): array
    {
        $others = [];
        foreach ($channels as $channel) {
            if ($channel->id === $salesChannelId) {
                continue;
            }

            $others[] = [
                'id' => $channel->id,
                'name' => $channel->name ?? '',
                'profileDomain' => $profileDomains[$channel->id] ?? null,
                'domainUrls' => array_map(static fn (SalesChannelDomainView $domain): string => $domain->url, $channel->domains),
            ];
        }

        return $others;
    }

    /**
     * @param list<array<string, mixed>> $signingKeys   keys as returned by UcpSigningKeyService::all()
     * @param array<mixed>               $domains       the channel's storefront domains ([['url' => ...], ...])
     * @param list<OtherChannel>         $otherChannels see {@see otherChannels()}
     *
     * @return list<Finding>
     */
    public function validate(
        string $salesChannelId,
        string $channelName,
        UcpConfig $config,
        array $signingKeys,
        array $domains,
        ?\DateTimeImmutable $now = null,
        array $otherChannels = [],
    ): array {
        $now ??= new \DateTimeImmutable();

        /** @var list<Finding> $findings */
        $findings = [];
        $add = static function (Severity $severity, string $code, string $message, ?string $remediation = null) use (&$findings, $salesChannelId, $channelName): void {
            $findings[] = new Finding($salesChannelId, $channelName, $severity, $code, $message, $remediation);
        };

        // Nothing is exposed while UCP is off, so its config problems are advisory only.
        if (!$config->active) {
            $add(
                Severity::Info,
                'inactive',
                'UCP is off on this sales channel; enable it in the Administration (Agentic Commerce > Exposure) to serve agents.',
            );

            return $findings;
        }

        $this->checkSignaturePolicy($config, $salesChannelId, $add);
        $this->checkSigningKeys($signingKeys, $salesChannelId, $now, $add);
        $this->checkExposureReadiness($config, $add);
        $this->checkProfileDomain($config, $domains, $add);
        $this->checkProfileDomainClaims($config, $otherChannels, $add);
        $this->checkPathPrefixedDomains($domains, $add);
        $this->checkIdempotency($config, $salesChannelId, $add);
        $this->checkEmbedded($config, $salesChannelId, $add);
        $this->checkIdentityLinkingScheme($config, $domains, $add);

        return $findings;
    }

    private function checkSignaturePolicy(UcpConfig $config, string $salesChannelId, callable $add): void
    {
        if ('off' === $config->signaturePolicy) {
            $add(
                Severity::Error,
                'signature_policy_off',
                'Signature verification is disabled (signaturePolicy=off) while UCP is exposed — inbound requests are neither verified nor logged.',
                \sprintf('bin/console ucp:config:set --sales-channel=%s --signature-policy=strict', $salesChannelId),
            );
        } elseif ('log' === $config->signaturePolicy) {
            $add(
                Severity::Warning,
                'signature_policy_log',
                'Signatures are logged but not enforced (signaturePolicy=log); invalid signatures are accepted. Use strict once integrations are verified.',
                \sprintf('bin/console ucp:config:set --sales-channel=%s --signature-policy=strict', $salesChannelId),
            );
        }
    }

    /**
     * @param list<array<string, mixed>> $signingKeys
     */
    private function checkSigningKeys(array $signingKeys, string $salesChannelId, \DateTimeImmutable $now, callable $add): void
    {
        $activeKeys = array_values(array_filter(
            $signingKeys,
            static fn (array $key): bool => 'active' === ($key['status'] ?? null),
        ));

        if ([] === $activeKeys) {
            $add(
                Severity::Error,
                'no_active_signing_key',
                'No active signing key for this channel — discovery cannot publish a public key and signed requests will fail.',
                \sprintf('bin/console ucp:signing-keys:generate --sales-channel=%s', $salesChannelId),
            );

            return;
        }

        $threshold = $now->add(new \DateInterval('P'.self::KEY_EXPIRY_WARNING_DAYS.'D'));
        foreach ($activeKeys as $key) {
            $retireAt = $key['retireAt'] ?? null;
            if (!\is_string($retireAt) || '' === $retireAt) {
                return; // A key without a retirement date keeps the channel covered.
            }

            try {
                $retiresAt = new \DateTimeImmutable($retireAt);
            } catch (\Exception) {
                return; // Unparseable date — do not raise a false rotation warning.
            }

            if ($retiresAt > $threshold) {
                return; // At least one active key survives the warning window.
            }
        }

        $add(
            Severity::Warning,
            'signing_keys_expiring',
            \sprintf('All active signing keys retire within %d days; generate a replacement before they lapse.', self::KEY_EXPIRY_WARNING_DAYS),
            \sprintf('bin/console ucp:signing-keys:generate --sales-channel=%s', $salesChannelId),
        );
    }

    private function checkExposureReadiness(UcpConfig $config, callable $add): void
    {
        if ([] === $config->enabledTransports) {
            $add(
                Severity::Error,
                'no_transports',
                'UCP is exposed but no transports are enabled, so agents have no way to reach it.',
                'Enable at least one transport in the Administration (Agentic Commerce > Exposure).',
            );
        }

        if ([] === $config->enabledCapabilities) {
            $add(
                Severity::Warning,
                'no_capabilities',
                'UCP is exposed but no capabilities are enabled, so it advertises nothing to transact.',
                'Enable capabilities in the Administration (Agentic Commerce > Exposure).',
            );
        }
    }

    /**
     * @param array<mixed> $domains
     */
    private function checkProfileDomain(UcpConfig $config, array $domains, callable $add): void
    {
        $profileDomain = $config->profileDomain;
        $hasProfileDomain = null !== $profileDomain && '' !== $profileDomain;

        if ([] === $domains && $hasProfileDomain) {
            $add(
                Severity::Warning,
                'no_storefront_domain',
                \sprintf(
                    'The sales channel has no storefront domain, so UCP is served on its profile domain %s only. Shopware answers there only when the frontend on that host forwards /.well-known/ucp, /.well-known/ucp/<version>, /ucp/ and the other enabled UCP routes to Shopware with the Host header, or an X-Forwarded-Host from a trusted proxy, set to that host: request signatures cover it.',
                    $profileDomain,
                ),
                'Forward the UCP routes from the frontend, or add a domain to the sales channel in the Administration.',
            );

            return;
        }

        if ([] === $domains) {
            $add(
                Severity::Error,
                'no_storefront_domain',
                'The sales channel has no storefront domain, so /.well-known/ucp cannot build a canonical profile URL.',
                'Add a domain to the sales channel in the Administration, or set a profile domain the frontend forwards: bin/console ucp:config:set --profile-domain=<URL>.',
            );

            return;
        }

        if (!$hasProfileDomain) {
            return;
        }

        $wantedHost = parse_url($profileDomain, \PHP_URL_HOST);
        foreach ($domains as $domain) {
            if (!\is_array($domain)) {
                continue;
            }

            $url = $domain['url'] ?? null;
            if (\is_string($url) && parse_url($url, \PHP_URL_HOST) === $wantedHost) {
                return;
            }
        }

        $add(
            Severity::Warning,
            'profile_domain_unmatched',
            \sprintf('profileDomain "%s" is not one of this channel\'s storefront domains; its profile URL answers only when the frontend on that host forwards /.well-known/ucp and the other enabled UCP routes to Shopware with the Host header set to that host.', $profileDomain),
            'Set profileDomain to one of the channel\'s domains in the Administration, or clear it to use the default.',
        );
    }

    /**
     * Mirrors {@see SalesChannelDomainResolver::resolveByAbsoluteUri()}: a sales channel domain wins
     * over a profile domain, and a profile domain two channels configure resolves to neither.
     *
     * @param list<OtherChannel> $otherChannels
     */
    private function checkProfileDomainClaims(UcpConfig $config, array $otherChannels, callable $add): void
    {
        $profileDomain = $config->profileDomain;
        if (null === $profileDomain || '' === $profileDomain) {
            return;
        }

        $profileDomainUrls = SalesChannelDomainResolver::normalizedUrlVariants($profileDomain);

        foreach ($otherChannels as $other) {
            $otherProfileDomain = $other['profileDomain'];
            if (null !== $otherProfileDomain && [] !== array_intersect($profileDomainUrls, SalesChannelDomainResolver::normalizedUrlVariants($otherProfileDomain))) {
                $add(
                    Severity::Error,
                    'profile_domain_duplicate',
                    \sprintf('Sales channel "%s" (%s) configures the same profile domain %s, so UCP requests on it are served for neither channel.', $other['name'], $other['id'], $profileDomain),
                    'Give each sales channel its own profile domain.',
                );
            }

            $domainUrl = self::domainUnder($profileDomainUrls, $other['domainUrls']);
            if (null !== $domainUrl) {
                $add(
                    Severity::Error,
                    'profile_domain_is_another_channels_domain',
                    \sprintf('The profile domain %s is on %s, a domain of sales channel "%s" (%s). A sales channel domain wins, so UCP requests there are served for that channel, not this one.', $profileDomain, $domainUrl, $other['name'], $other['id']),
                    'Set a profile domain that no other sales channel has as a domain.',
                );
            }
        }
    }

    /**
     * The first domain the profile domain lies on, whatever the scheme of either.
     *
     * @param list<string> $profileDomainUrls
     * @param list<string> $domainUrls
     */
    private static function domainUnder(array $profileDomainUrls, array $domainUrls): ?string
    {
        $withoutScheme = static fn (string $url): string => (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $url);

        foreach ($domainUrls as $domainUrl) {
            foreach (SalesChannelDomainResolver::normalizedUrlVariants($domainUrl) as $domainUrlVariant) {
                foreach ($profileDomainUrls as $profileDomainUrl) {
                    if (str_starts_with($withoutScheme($profileDomainUrl), $withoutScheme($domainUrlVariant))) {
                        return $domainUrl;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $domains
     */
    private function checkPathPrefixedDomains(array $domains, callable $add): void
    {
        $pathPrefixedUrls = [];
        foreach ($domains as $domain) {
            $url = \is_array($domain) ? ($domain['url'] ?? null) : null;
            if (!\is_string($url)) {
                continue;
            }

            if ('' === rtrim((string) parse_url($url, \PHP_URL_PATH), '/')) {
                return;
            }

            $pathPrefixedUrls[] = $url;
        }

        if ([] === $pathPrefixedUrls) {
            return;
        }

        $add(
            Severity::Warning,
            'path_prefixed_domain',
            \sprintf(
                'Every storefront domain of this channel has a path (%s). UCP requires a business profile at /.well-known/ucp on the root of its origin (RFC 8615, section 3: https://www.rfc-editor.org/rfc/rfc8615.html#section-3), so agents cannot discover this channel and a conformant platform rejects its signed webhooks.',
                implode(', ', $pathPrefixedUrls),
            ),
            'Add a domain without a path to the sales channel in the Administration, for example a subdomain.',
        );
    }

    private function checkIdempotency(UcpConfig $config, string $salesChannelId, callable $add): void
    {
        if (!$config->idempotencyRequired) {
            $add(
                Severity::Warning,
                'idempotency_not_required',
                'Idempotency keys are not required on write requests, so a retried agent call can double-submit (e.g. place two orders).',
                \sprintf('bin/console ucp:config:set --sales-channel=%s --idempotency=true', $salesChannelId),
            );
        }
    }

    private function checkEmbedded(UcpConfig $config, string $salesChannelId, callable $add): void
    {
        $hasOrigins = [] !== $config->embeddedAllowedOrigins;
        $hasAncestors = [] !== $config->embeddedFrameAncestors;

        if ($hasOrigins === $hasAncestors) {
            return; // Both set or both empty — consistent.
        }

        if ($hasOrigins) {
            $add(
                Severity::Warning,
                'embedded_frame_ancestors_missing',
                'embeddedAllowedOrigins is set but embeddedFrameAncestors is empty; no embedded session is offered and every embedded page load is refused.',
                \sprintf('bin/console ucp:config:set --sales-channel=%s --embedded-frame-ancestors=<origin>', $salesChannelId),
            );

            return;
        }

        $add(
            Severity::Warning,
            'embedded_allowed_origins_missing',
            'embeddedFrameAncestors is set but embeddedAllowedOrigins is empty; embedded pages will return a controlled error for cross-origin requests.',
            \sprintf('bin/console ucp:config:set --sales-channel=%s --embedded-allowed-origins=<origin>', $salesChannelId),
        );
    }

    /**
     * Mirrors ShopwareRuntimeConfigResolver, which leaves identity linking out on a base URI that is
     * not https: the base URI is the OAuth issuer, and RFC 8414 section 2 requires https.
     *
     * @param array<mixed> $domains
     */
    private function checkIdentityLinkingScheme(UcpConfig $config, array $domains, callable $add): void
    {
        if (!\in_array(UcpCapabilityCatalog::CONFIG_IDENTITY_LINKING, $config->enabledCapabilities, true)) {
            return;
        }

        $baseUris = null !== $config->profileDomain && '' !== $config->profileDomain
            ? [$config->profileDomain]
            : array_filter(array_map(static fn (mixed $domain): mixed => \is_array($domain) ? ($domain['url'] ?? null) : null, $domains), \is_string(...));
        $httpBaseUris = array_filter($baseUris, static fn (string $uri): bool => !str_starts_with($uri, 'https://'));
        if ([] === $httpBaseUris) {
            return;
        }

        $add(
            Severity::Warning,
            'identity_linking_requires_https',
            \sprintf(
                'Identity linking is enabled but is not served through %s. The base URI is the OAuth issuer, which RFC 8414 requires to be https (section 2: https://www.rfc-editor.org/rfc/rfc8414.html#section-2).',
                implode(', ', $httpBaseUris),
            ),
            'Serve the channel on an https domain, or set an https profileDomain.',
        );
    }
}
