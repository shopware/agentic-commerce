<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Functional\Ucp;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigResolver;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Ucp\Sdk\Security\Exception\UnsafeUrlException;
use Ucp\Sdk\Security\UrlSafetyValidator;
use Ucp\Sdk\Security\ValidatedProfileUri;

/**
 * A platform whose profile is hosted outside the shop, under each platform policy.
 *
 * The SDK enforces the platform policy where it fetches the platform profile, and the functional
 * suite replaces that fetch with `StaticAgentProfileFetcher`, so a request through the stub would
 * pass under any policy. These tests therefore take the runtime configuration the plugin builds for
 * the channel and hand its security settings to the SDK's own `UrlSafetyValidator`, the check the
 * fetch runs first, with DNS answered locally. The signed end-to-end case is
 * `tests/acceptance/tests/UcpProtocol/platform-policy.spec.ts`.
 *
 * @internal
 */
final class UcpPlatformPolicyTest extends TestCase
{
    use UcpFlowTestBehaviour;

    private const UNLISTED_PROFILE = 'https://platform.example/.well-known/ucp';

    #[Test]
    public function testAnUnlistedPlatformIsRefusedWhenOnlyListedPlatformsAreAccepted(): void
    {
        $this->configureUcpRuntime();
        $this->savePlatformPolicy('listed');

        $this->expectException(UnsafeUrlException::class);

        $this->validateProfileUri(self::UNLISTED_PROFILE);
    }

    #[Test]
    public function testAnUnlistedPlatformIsAcceptedWhenAllPlatformsAreAccepted(): void
    {
        $this->configureUcpRuntime();
        $this->savePlatformPolicy('all');

        $validated = $this->validateProfileUri(self::UNLISTED_PROFILE);

        self::assertSame('platform.example', $validated->host);
    }

    #[Test]
    public function testAListedPlatformIsAcceptedWhenOnlyListedPlatformsAreAccepted(): void
    {
        $this->configureUcpRuntime();
        static::getContainer()->get(UcpConfigService::class)->saveConfig([
            'platformPolicy' => 'listed',
            'platformAllowlist' => ['platform.example'],
        ], $this->ucpSalesChannelId);

        $validated = $this->validateProfileUri(self::UNLISTED_PROFILE);

        self::assertSame('platform.example', $validated->host);
    }

    private function savePlatformPolicy(string $platformPolicy): void
    {
        static::getContainer()->get(UcpConfigService::class)->saveConfig(
            ['platformPolicy' => $platformPolicy],
            $this->ucpSalesChannelId,
        );
    }

    private function validateProfileUri(string $profileUri): ValidatedProfileUri
    {
        $container = static::getContainer();
        $runtimeConfig = $container->get(ShopwareRuntimeConfigResolver::class)->forChannel(
            $container->get(UcpConfigService::class)->getConfig($this->ucpSalesChannelId),
            $this->ucpSalesChannelId,
            $this->ucpDomain,
        );
        self::assertNotNull($runtimeConfig, 'Expected the saved UCP config to serve something.');

        return (new UrlSafetyValidator($runtimeConfig->security, false, static fn (): array => ['93.184.216.34']))->validate($profileUri);
    }
}
