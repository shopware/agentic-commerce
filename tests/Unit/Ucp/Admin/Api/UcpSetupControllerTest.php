<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Admin\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Swag\AgenticCommerce\AgenticFiles\AgenticFilesCoreBridgeInterface;
use Swag\AgenticCommerce\Tests\Unit\InMemoryUcpConfigRepository;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Setup\BuildsSetupChannelLoader;
use Swag\AgenticCommerce\Tests\Unit\UcpSigningKeyServiceTestSigningKeyManager;
use Swag\AgenticCommerce\Tests\Unit\UcpSigningKeyServiceTestTenantRepository;
use Swag\AgenticCommerce\Ucp\Admin\Api\UcpSetupController;
use Swag\AgenticCommerce\Ucp\Admin\SigningKey\UcpSigningKeyService;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Config\Validation\UcpConfigValidator;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupException;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupOverviewProvider;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupPreparer;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[CoversClass(UcpSetupController::class)]
#[CoversClass(UcpSetupException::class)]
class UcpSetupControllerTest extends TestCase
{
    use BuildsSetupChannelLoader;

    private const SHOP = '0191aaaaaaaa7000aaaaaaaaaaaaaaaa';
    private const ACTIVE_SHOP = '0191bbbbbbbb7000bbbbbbbbbbbbbbbb';

    private InMemoryUcpConfigRepository $configs;

    private UcpSetupController $controller;

    protected function setUp(): void
    {
        $this->configs = new InMemoryUcpConfigRepository([
            self::ACTIVE_SHOP => UcpConfig::fromArray(['active' => true]),
        ]);
        $keys = new UcpSigningKeyService(new UcpSigningKeyServiceTestTenantRepository(), new UcpSigningKeyServiceTestSigningKeyManager());
        $configService = new UcpConfigService($this->configs, $this->createStub(LegacyConfigStoreInterface::class), null, $keys);
        $loader = $this->setupChannelLoader([
            ['id' => self::SHOP, 'name' => 'Shop'],
            ['id' => self::ACTIVE_SHOP, 'name' => 'Active shop'],
        ]);

        $this->controller = new UcpSetupController(
            new UcpSetupOverviewProvider($loader, $configService, $keys, new UcpConfigValidator(), $this->createStub(AgenticFilesCoreBridgeInterface::class)),
            new UcpSetupPreparer($loader, $configService, $keys, new UcpConfigValidator()),
        );
    }

    public function testPrepareSummarisesThePerChannelResults(): void
    {
        $response = $this->controller->prepare($this->request(['salesChannelIds' => [strtoupper(self::SHOP), self::ACTIVE_SHOP, self::SHOP]]), Context::createDefaultContext());

        $body = json_decode((string) $response->getContent(), true);
        static::assertSame(200, $response->getStatusCode());
        static::assertSame(['requested' => 2, 'prepared' => 1, 'preparedWithWarnings' => 0, 'alreadyActive' => 1, 'failed' => 0], $body['data']['summary']);
        static::assertSame([self::SHOP, self::ACTIVE_SHOP], array_column($body['data']['results'], 'salesChannelId'));
        static::assertTrue($this->configs->find(self::SHOP)?->active);
    }

    public function testOverviewWrapsTheReadiness(): void
    {
        $body = json_decode((string) $this->controller->overview(Context::createDefaultContext())->getContent(), true);

        static::assertSame('setup_needed', $body['data']['status']);
        static::assertSame([self::SHOP], array_column($body['data']['candidates'], 'salesChannelId'));
    }

    #[DataProvider('invalidBodies')]
    public function testARequestThatIsNotJustSalesChannelIdsIsRefusedBeforeAnyWrite(string $body, string $errorCode): void
    {
        try {
            $this->controller->prepare(new Request(content: $body), Context::createDefaultContext());
            static::fail('The request should have been refused.');
        } catch (UcpSetupException $exception) {
            static::assertSame($errorCode, $exception->getErrorCode());
            static::assertSame(400, $exception->getStatusCode());
        }

        static::assertFalse($this->configs->find(self::SHOP)->active ?? false);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'not JSON' => ['{', UcpSetupException::INVALID_PAYLOAD];
        yield 'config sent along with the ids' => [json_encode(['salesChannelIds' => [self::SHOP], 'config' => ['platformPolicy' => 'all']], \JSON_THROW_ON_ERROR), UcpSetupException::INVALID_PAYLOAD];
        yield 'no ids' => [json_encode(['salesChannelIds' => []], \JSON_THROW_ON_ERROR), UcpSetupException::INVALID_PAYLOAD];
        yield 'ids as an object' => [json_encode(['salesChannelIds' => ['a' => self::SHOP]], \JSON_THROW_ON_ERROR), UcpSetupException::INVALID_PAYLOAD];
        yield 'an id that is not a uuid' => [json_encode(['salesChannelIds' => ['../etc']], \JSON_THROW_ON_ERROR), UcpSetupException::INVALID_PAYLOAD];
        yield 'more ids than one request may carry' => [
            json_encode(['salesChannelIds' => array_map(static fn (int $i): string => str_pad(dechex($i), 32, '0', \STR_PAD_LEFT), range(1, 21))], \JSON_THROW_ON_ERROR),
            UcpSetupException::TOO_MANY_SALES_CHANNELS,
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body): Request
    {
        return new Request(content: json_encode($body, \JSON_THROW_ON_ERROR));
    }
}
