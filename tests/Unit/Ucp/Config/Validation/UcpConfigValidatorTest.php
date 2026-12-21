<?php

declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Config\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\Validation\Finding;
use Swag\AgenticCommerce\Ucp\Config\Validation\Severity;
use Swag\AgenticCommerce\Ucp\Config\Validation\UcpConfigValidator;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainView;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelView;

/**
 * @internal
 */
#[CoversClass(UcpConfigValidator::class)]
class UcpConfigValidatorTest extends TestCase
{
    private const CHANNEL_ID = '0191aaaaaaaa7000aaaaaaaaaaaaaaaa';

    /** @var list<array{url: string}> */
    private const DOMAINS = [['url' => 'https://shop.example.com']];

    public function testAHealthyActiveChannelHasNoFindings(): void
    {
        $findings = $this->validate($this->config(), [$this->activeKey()], self::DOMAINS);

        static::assertSame([], $findings);
    }

    public function testAnInactiveChannelIsAdvisoryOnly(): void
    {
        $findings = $this->validate($this->config(active: false), [], []);

        static::assertCount(1, $findings);
        static::assertSame('inactive', $findings[0]->code);
        static::assertSame(Severity::Info, $findings[0]->severity);
    }

    public function testFindingArrayKeepsPublicJsonShape(): void
    {
        $finding = new Finding(
            self::CHANNEL_ID,
            'Storefront',
            Severity::Warning,
            'signature_policy_log',
            'Signature policy is set to log mode.',
            'Switch the signature policy to strict before production use.',
        );

        static::assertSame([
            'salesChannelId' => self::CHANNEL_ID,
            'salesChannelName' => 'Storefront',
            'severity' => 'warning',
            'code' => 'signature_policy_log',
            'message' => 'Signature policy is set to log mode.',
            'remediation' => 'Switch the signature policy to strict before production use.',
        ], $finding->toArray());
    }

    public function testSignaturePolicyOffIsAnError(): void
    {
        $findings = $this->validate($this->config(signaturePolicy: 'off'), [$this->activeKey()], self::DOMAINS);

        $this->assertFindingSeverity($findings, 'signature_policy_off', Severity::Error);
    }

    public function testSignaturePolicyLogIsAWarning(): void
    {
        $findings = $this->validate($this->config(signaturePolicy: 'log'), [$this->activeKey()], self::DOMAINS);

        $this->assertFindingSeverity($findings, 'signature_policy_log', Severity::Warning);
    }

    public function testNoActiveSigningKeyIsAnError(): void
    {
        $findings = $this->validate($this->config(), [['kid' => 'old', 'status' => 'retired', 'retireAt' => null]], self::DOMAINS);

        $this->assertFindingSeverity($findings, 'no_active_signing_key', Severity::Error);
    }

    public function testAllActiveKeysExpiringSoonIsAWarning(): void
    {
        $now = new \DateTimeImmutable('2026-07-02T00:00:00+00:00');
        $soon = $now->add(new \DateInterval('P5D'))->format(\DATE_ATOM);

        $findings = $this->validate($this->config(), [$this->activeKey($soon)], self::DOMAINS, $now);

        $this->assertFindingSeverity($findings, 'signing_keys_expiring', Severity::Warning);
    }

    public function testAKeyWithoutRetirementDateDoesNotWarn(): void
    {
        $findings = $this->validate($this->config(), [$this->activeKey()], self::DOMAINS);

        static::assertNotContains('signing_keys_expiring', $this->codes($findings));
    }

    public function testNoTransportsIsAnError(): void
    {
        $findings = $this->validate($this->config(transports: []), [$this->activeKey()], self::DOMAINS);

        $this->assertFindingSeverity($findings, 'no_transports', Severity::Error);
    }

    public function testNoCapabilitiesIsAWarning(): void
    {
        $findings = $this->validate($this->config(capabilities: []), [$this->activeKey()], self::DOMAINS);

        $this->assertFindingSeverity($findings, 'no_capabilities', Severity::Warning);
    }

    public function testNoStorefrontDomainIsAnError(): void
    {
        $findings = $this->validate($this->config(profileDomain: null), [$this->activeKey()], []);

        $this->assertFindingSeverity($findings, 'no_storefront_domain', Severity::Error);
    }

    public function testNoStorefrontDomainWithAProfileDomainIsAWarningThatTheFrontendMustForwardTheUcpRoutes(): void
    {
        $findings = $this->validate($this->config(profileDomain: 'https://frontend.example'), [$this->activeKey()], []);

        $this->assertFindingSeverity($findings, 'no_storefront_domain', Severity::Warning);
        $message = $this->finding($findings, 'no_storefront_domain')->message;
        static::assertStringContainsString('https://frontend.example', $message);
        static::assertStringContainsString('forwards /.well-known/ucp', $message);
        static::assertStringContainsString('Host header', $message);
    }

    public function testAProfileDomainAnotherChannelAlsoConfiguresIsAnError(): void
    {
        $findings = $this->validate(
            $this->config(profileDomain: 'https://frontend.example'),
            [$this->activeKey()],
            [],
            otherChannels: [$this->otherChannel(profileDomain: 'https://FRONTEND.example:443/')],
        );

        $this->assertFindingSeverity($findings, 'profile_domain_duplicate', Severity::Error);
        static::assertStringContainsString('Headless B', $this->finding($findings, 'profile_domain_duplicate')->message);
    }

    public function testAProfileDomainOnADomainOfAnotherChannelIsAnErrorWhateverItsScheme(): void
    {
        $findings = $this->validate(
            $this->config(profileDomain: 'https://frontend.example'),
            [$this->activeKey()],
            [],
            otherChannels: [$this->otherChannel(domainUrls: ['http://frontend.example'])],
        );

        $this->assertFindingSeverity($findings, 'profile_domain_is_another_channels_domain', Severity::Error);
    }

    public function testAProfileDomainUnderTheRootDomainOfAnotherChannelIsAnError(): void
    {
        $findings = $this->validate(
            $this->config(profileDomain: 'https://frontend.example/de'),
            [$this->activeKey()],
            [],
            otherChannels: [$this->otherChannel(domainUrls: ['https://frontend.example'])],
        );

        $this->assertFindingSeverity($findings, 'profile_domain_is_another_channels_domain', Severity::Error);
    }

    public function testAProfileDomainNoOtherChannelClaimsHasNoClaimFinding(): void
    {
        $findings = $this->validate(
            $this->config(profileDomain: 'https://frontend.example'),
            [$this->activeKey()],
            [],
            otherChannels: [$this->otherChannel(profileDomain: 'https://other-frontend.example', domainUrls: ['https://frontend.example/de', 'https://frontend.example.org'])],
        );

        static::assertNotContains('profile_domain_duplicate', $this->codes($findings));
        static::assertNotContains('profile_domain_is_another_channels_domain', $this->codes($findings));
    }

    public function testOtherChannelsLeavesOutTheValidatedChannelAndCarriesTheirProfileDomainsAndDomains(): void
    {
        $others = UcpConfigValidator::otherChannels(self::CHANNEL_ID, [
            new SalesChannelView(self::CHANNEL_ID, 'Storefront', 'type', true, [new SalesChannelDomainView('d1', 'https://shop.example.com', 'lang', null)]),
            new SalesChannelView('0191bbbbbbbb7000bbbbbbbbbbbbbbbb', null, 'type', true, [new SalesChannelDomainView('d2', 'https://b.example', 'lang', null)]),
        ], [self::CHANNEL_ID => 'https://frontend.example', '0191bbbbbbbb7000bbbbbbbbbbbbbbbb' => 'https://b-frontend.example']);

        static::assertSame([[
            'id' => '0191bbbbbbbb7000bbbbbbbbbbbbbbbb',
            'name' => '',
            'profileDomain' => 'https://b-frontend.example',
            'domainUrls' => ['https://b.example'],
        ]], $others);
    }

    public function testProfileDomainNotServedByChannelIsAWarning(): void
    {
        $findings = $this->validate(
            $this->config(profileDomain: 'https://other.example.org'),
            [$this->activeKey()],
            self::DOMAINS,
        );

        $this->assertFindingSeverity($findings, 'profile_domain_unmatched', Severity::Warning);
    }

    public function testAChannelOnlyOnPathPrefixedDomainsIsAWarning(): void
    {
        $findings = $this->validate(
            $this->config(),
            [$this->activeKey()],
            [['url' => 'https://shop.example.com/de'], ['url' => 'https://shop.example.com/at/']],
        );

        $this->assertFindingSeverity($findings, 'path_prefixed_domain', Severity::Warning);
    }

    public function testAPathPrefixedDomainNextToARootDomainDoesNotWarn(): void
    {
        $findings = $this->validate(
            $this->config(),
            [$this->activeKey()],
            [['url' => 'https://shop.example.com/de'], ['url' => 'https://de.shop.example.com/']],
        );

        static::assertNotContains('path_prefixed_domain', $this->codes($findings));
    }

    public function testIdempotencyDisabledIsAWarning(): void
    {
        $findings = $this->validate($this->config(idempotencyRequired: false), [$this->activeKey()], self::DOMAINS);

        $this->assertFindingSeverity($findings, 'idempotency_not_required', Severity::Warning);
    }

    public function testEmbeddedOriginsWithoutFrameAncestorsIsAWarning(): void
    {
        $findings = $this->validate(
            $this->config(embeddedOrigins: ['https://chatgpt.com'], embeddedAncestors: []),
            [$this->activeKey()],
            self::DOMAINS,
        );

        $this->assertFindingSeverity($findings, 'embedded_frame_ancestors_missing', Severity::Warning);
    }

    public function testEmbeddedFrameAncestorsWithoutOriginsIsAWarning(): void
    {
        $findings = $this->validate(
            $this->config(embeddedOrigins: [], embeddedAncestors: ['https://chatgpt.com']),
            [$this->activeKey()],
            self::DOMAINS,
        );

        $this->assertFindingSeverity($findings, 'embedded_allowed_origins_missing', Severity::Warning);
    }

    public function testIdentityLinkingOnAnHttpDomainIsAWarning(): void
    {
        $findings = $this->validate(
            $this->config(profileDomain: null, capabilities: ['catalog', 'identity_linking']),
            [$this->activeKey()],
            [['url' => 'https://shop.example.com'], ['url' => 'http://shop.example.com']],
        );

        $this->assertFindingSeverity($findings, 'identity_linking_requires_https', Severity::Warning);
        static::assertStringContainsString('http://shop.example.com', $findings[0]->message);
        static::assertStringNotContainsString('https://shop.example.com', $findings[0]->message);
    }

    public function testIdentityLinkingBehindAnHttpsProfileDomainDoesNotWarn(): void
    {
        $findings = $this->validate(
            $this->config(profileDomain: 'https://shop.example.com', capabilities: ['catalog', 'identity_linking']),
            [$this->activeKey()],
            [['url' => 'http://shop.example.com']],
        );

        static::assertNotContains('identity_linking_requires_https', $this->codes($findings));
    }

    public function testAnHttpDomainWithoutIdentityLinkingDoesNotWarn(): void
    {
        $findings = $this->validate(
            $this->config(profileDomain: null),
            [$this->activeKey()],
            [['url' => 'http://shop.example.com']],
        );

        static::assertSame([], $findings);
    }

    /**
     * @param list<array<string, mixed>>                                                                  $keys
     * @param list<array{url: string}>                                                                    $domains
     * @param list<array{id: string, name: string, profileDomain: string|null, domainUrls: list<string>}> $otherChannels
     *
     * @return list<Finding>
     */
    private function validate(UcpConfig $config, array $keys, array $domains, ?\DateTimeImmutable $now = null, array $otherChannels = []): array
    {
        return (new UcpConfigValidator())->validate(self::CHANNEL_ID, 'Storefront', $config, $keys, $domains, $now, $otherChannels);
    }

    /**
     * @param list<string> $domainUrls
     *
     * @return array{id: string, name: string, profileDomain: string|null, domainUrls: list<string>}
     */
    private function otherChannel(?string $profileDomain = null, array $domainUrls = []): array
    {
        return ['id' => '0191bbbbbbbb7000bbbbbbbbbbbbbbbb', 'name' => 'Headless B', 'profileDomain' => $profileDomain, 'domainUrls' => $domainUrls];
    }

    /**
     * @param list<Finding> $findings
     */
    private function finding(array $findings, string $code): Finding
    {
        foreach ($findings as $finding) {
            if ($finding->code === $code) {
                return $finding;
            }
        }

        static::fail(\sprintf('Expected a finding with code "%s"; got: %s', $code, implode(', ', $this->codes($findings))));
    }

    /**
     * @return array<string, mixed>
     */
    private function activeKey(?string $retireAt = null): array
    {
        return ['kid' => 'k1', 'status' => 'active', 'retireAt' => $retireAt];
    }

    /**
     * @param list<string> $capabilities
     * @param list<string> $transports
     * @param list<string> $embeddedOrigins
     * @param list<string> $embeddedAncestors
     */
    private function config(
        bool $active = true,
        string $signaturePolicy = 'strict',
        bool $idempotencyRequired = true,
        ?string $profileDomain = 'https://shop.example.com',
        array $capabilities = ['catalog'],
        array $transports = ['rest'],
        array $embeddedOrigins = [],
        array $embeddedAncestors = [],
    ): UcpConfig {
        return new UcpConfig(
            active: $active,
            profileDomain: $profileDomain,
            enabledCapabilities: $capabilities,
            enabledTransports: $transports,
            embeddedAllowedOrigins: $embeddedOrigins,
            embeddedFrameAncestors: $embeddedAncestors,
            signaturePolicy: $signaturePolicy,
            idempotencyRequired: $idempotencyRequired,
        );
    }

    /**
     * @param list<Finding> $findings
     */
    private function assertFindingSeverity(array $findings, string $code, Severity $expected): void
    {
        foreach ($findings as $finding) {
            if ($finding->code === $code) {
                static::assertSame($expected, $finding->severity, "Finding {$code} has unexpected severity");
                static::assertNotSame('', $finding->message);

                return;
            }
        }

        static::fail(\sprintf('Expected a finding with code "%s"; got: %s', $code, implode(', ', $this->codes($findings))));
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<string>
     */
    private function codes(array $findings): array
    {
        return array_map(static fn (Finding $finding): string => $finding->code, $findings);
    }
}
