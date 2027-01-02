<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Admin\SigningKey;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Swag\AgenticCommerce\Ucp\Admin\SigningKey\SigningKeyProvisioner;
use Swag\AgenticCommerce\Ucp\Admin\SigningKey\UcpSigningKeyService;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Ucp\Sdk\Security\DefaultSigningKeyManager;

/** @internal */
#[CoversClass(SigningKeyProvisioner::class)]
final class SigningKeyProvisionerTest extends TestCase
{
    public function testAContainerBuildCreatesTheMissingKeyOfAnActiveSalesChannel(): void
    {
        $signingKeyService = new UcpSigningKeyService(new InMemorySigningKeyRepository(), new DefaultSigningKeyManager());
        $repository = $this->createMock(UcpConfigRepositoryInterface::class);
        $repository->method('activeSalesChannelIds')->willReturn(['channel']);
        $repository->method('findMany')->willReturn(['channel' => UcpConfig::fromArray(['active' => true])]);
        $configService = new UcpConfigService($repository, $this->createMock(LegacyConfigStoreInterface::class), signingKeyService: $signingKeyService);
        $provisioner = new SigningKeyProvisioner(static fn (): UcpConfigService => $configService, $this->createMock(LoggerInterface::class));

        $provisioner->warmUp('/cache');

        static::assertFalse($provisioner->isOptional());
        static::assertCount(1, $signingKeyService->all('channel'));
    }

    public function testAFailureIsLoggedAndDoesNotStopTheContainerBuild(): void
    {
        $failure = new \RuntimeException('Unknown column tenant_id');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(static::once())->method('error')->with(static::stringContains('ucp:config:validate'), ['exception' => $failure]);

        $provisioner = new SigningKeyProvisioner(static fn (): UcpConfigService => throw $failure, $logger);

        static::assertSame([], $provisioner->warmUp('/cache'));
    }
}
