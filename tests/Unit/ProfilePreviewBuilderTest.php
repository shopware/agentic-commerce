<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigResolver;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Profile\ProfilePreviewBuilder;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\RequestStack;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Profile\BusinessProfile;
use Ucp\Sdk\Domain\Profile\ProfileEntity;
use Ucp\Sdk\Domain\Security\AgentKeyDirectory;
use Ucp\Sdk\Domain\Security\ManagedSigningKey;
use Ucp\Sdk\Domain\Security\PublicSigningKey;
use Ucp\Sdk\Protocol\ProtocolPackInterface;
use Ucp\Sdk\Protocol\ProtocolPackRegistry;
use Ucp\Sdk\Protocol\Version\V20260408\ProtocolPack as ProtocolPack20260408;
use Ucp\Sdk\Protocol\Version\V20260825\ProtocolPack as ProtocolPack20260825;
use Ucp\Sdk\Repository\ManagedSigningKeyRepositoryInterface;
use Ucp\Sdk\Repository\Record\SigningKeyRecord;
use Ucp\Sdk\Service\ProfileBuilderInterface;
use Ucp\Sdk\Service\SigningKeyManagerInterface;
use Ucp\Sdk\Symfony\Bridge\PublishedSigningKeysResolver;

/** @internal */
#[CoversClass(ProfilePreviewBuilder::class)]
final class ProfilePreviewBuilderTest extends TestCase
{
    /** @var list<SigningKeyRecord> */
    private array $signingKeyRecords = [];

    private ?RuntimeConfig $builtWith = null;

    private ?string $builtForVersion = null;

    private ?AgentKeyDirectory $builtWithKeys = null;

    private bool $profileBuilt = false;

    #[Test]
    public function testItRendersTheProfileDiscoveryWouldServeForTheChannel(): void
    {
        $preview = $this->build(UcpConfig::fromArray(['active' => true, 'enabledCapabilities' => ['order']]));

        self::assertSame('sales-channel-id', $this->builtWith?->tenantId);
        self::assertSame(['dev.ucp.shopping.order'], $this->builtWith->protocol->enabledCapabilities);
        self::assertSame('2026-08-25', $this->builtForVersion);
        self::assertSame('2026-08-25', $preview['ucp']['version']);
        self::assertSame(['dev.ucp.shopping.order'], array_keys($preview['ucp']['capabilities']));
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('baseUriProvider')]
    #[Test]
    public function testItRendersTheProfileForTheChannelsPublicBaseUri(array $payload, string $expectedBaseUri): void
    {
        $this->build(UcpConfig::fromArray(['active' => true, ...$payload]));

        self::assertSame($expectedBaseUri, $this->builtWith?->protocol->baseUri);
        self::assertSame($expectedBaseUri.'/.well-known/ucp', $this->builtWithKeys?->uri);
    }

    /**
     * @return iterable<string, array{payload: array<string, mixed>, expectedBaseUri: string}>
     */
    public static function baseUriProvider(): iterable
    {
        yield 'the first sales channel domain' => [
            'payload' => [],
            'expectedBaseUri' => 'https://merchant.example',
        ];

        yield 'the configured profile domain' => [
            'payload' => ['profileDomain' => 'https://custom.example/'],
            'expectedBaseUri' => 'https://custom.example',
        ];
    }

    #[Test]
    public function testItPublishesTheChannelsActiveSigningKeys(): void
    {
        $this->signingKeyRecords = [
            new SigningKeyRecord('key-1', 'public-pem', 'private-pem', 'ES256'),
            new SigningKeyRecord('key-unknown', 'public-pem', 'private-pem', 'RS256'),
        ];

        $preview = $this->build(UcpConfig::fromArray(['active' => true]));

        self::assertSame([['kid' => 'key-1']], $preview['keys']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('configServingNothingProvider')]
    #[Test]
    public function testItRendersAConfigThatServesNothingAsAnEmptyProfile(array $payload): void
    {
        $this->signingKeyRecords = [new SigningKeyRecord('key-1', 'public-pem', 'private-pem', 'ES256')];

        $preview = $this->build(UcpConfig::fromArray($payload));

        self::assertFalse($this->profileBuilt);
        self::assertSame('2026-08-25', $preview['ucp']['version']);
        self::assertSame([], $preview['ucp']['services']);
        self::assertSame([], $preview['ucp']['capabilities']);
        self::assertSame([], $preview['ucp']['payment_handlers']);
        self::assertSame([['kid' => 'key-1']], $preview['keys']);
    }

    /**
     * @return iterable<string, array{payload: array<string, mixed>}>
     */
    public static function configServingNothingProvider(): iterable
    {
        yield 'inactive' => ['payload' => ['active' => false]];

        yield 'no transport' => ['payload' => ['active' => true, 'enabledTransports' => []]];
    }

    #[Test]
    public function testItHandsDiscoveryTheEmptyProfileOfAConfigThatServesNothing(): void
    {
        $this->signingKeyRecords = [new SigningKeyRecord('key-1', 'public-pem', 'private-pem', 'ES256')];

        $document = $this->previewBuilder()->servingNothing(UcpConfig::fromArray(['active' => false]), 'https://merchant.example', 'sales-channel-id');

        self::assertNotNull($document);
        $document = json_decode(json_encode($document, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertFalse($this->profileBuilt);
        self::assertSame([], $document['ucp']['services']);
        self::assertSame([], $document['ucp']['capabilities']);
        self::assertSame([], $document['ucp']['payment_handlers']);
        self::assertSame([['kid' => 'key-1']], $document['keys']);
    }

    #[Test]
    public function testItLeavesDiscoveryOfAConfigThatServesSomethingToTheSdk(): void
    {
        $document = $this->previewBuilder()->servingNothing(UcpConfig::fromArray(['active' => true, 'enabledCapabilities' => ['order']]), 'https://merchant.example', 'sales-channel-id');

        self::assertNull($document);
        self::assertFalse($this->profileBuilt);
    }

    /**
     * The document as the admin receives it, JSON-encoded and decoded.
     *
     * @return array<string, mixed>
     */
    private function build(UcpConfig $config): array
    {
        $document = json_decode(json_encode($this->previewBuilder()->build($config, 'https://merchant.example', 'sales-channel-id'), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }

    private function previewBuilder(): ProfilePreviewBuilder
    {
        $profileBuilder = $this->createMock(ProfileBuilderInterface::class);
        $profileBuilder->method('build')->willReturnCallback(
            function (RuntimeConfig $config, ProtocolPackInterface $pack, AgentKeyDirectory $keys): BusinessProfile {
                $this->profileBuilt = true;
                $this->builtWith = $config;
                $this->builtForVersion = $pack->version()->value;
                $this->builtWithKeys = $keys;

                return new BusinessProfile(
                    $pack->version()->value,
                    capabilities: array_fill_keys($config->protocol->enabledCapabilities, [
                        new ProfileEntity('dev.ucp.shopping.order', $pack->version()->value),
                    ]),
                    keys: $keys,
                );
            },
        );

        $signingKeys = $this->createMock(ManagedSigningKeyRepositoryInterface::class);
        $signingKeys->method('active')->with('sales-channel-id')->willReturn($this->signingKeyRecords);

        $signingKeyManager = $this->createMock(SigningKeyManagerInterface::class);
        $signingKeyManager->method('toPublicKey')->willReturnCallback(
            static fn (ManagedSigningKey $key): PublicSigningKey => new PublicSigningKey($key->kid, $key->algorithm, $key->publicKeyPem, 'thumbprint', jwk: ['kid' => $key->kid]),
        );

        /** @var StaticEntityRepository<SalesChannelDomainCollection> $domainRepository */
        $domainRepository = new StaticEntityRepository([]);

        return new ProfilePreviewBuilder(
            new ShopwareRuntimeConfigResolver(
                RuntimeConfig::builder('https://bundle.example')->build(),
                new RequestSalesChannelResolver(new SalesChannelDomainResolver($domainRepository), new RequestStack()),
                new UcpConfigService($this->createMock(UcpConfigRepositoryInterface::class), $this->createMock(LegacyConfigStoreInterface::class)),
                new ShopwareVersionDetector('6.7.0.0'),
            ),
            $profileBuilder,
            new ProtocolPackRegistry([new ProtocolPack20260825(), new ProtocolPack20260408()]),
            new PublishedSigningKeysResolver($signingKeys, $signingKeyManager),
        );
    }
}
