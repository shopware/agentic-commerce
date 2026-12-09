<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Profile;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\ShopwareRuntimeConfigResolver;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Profile\ProfilePreviewBuilder;
use Swag\AgenticCommerce\Ucp\Profile\ServingNothingProfileListener;
use Swag\AgenticCommerce\Ucp\SalesChannel\RequestSalesChannelResolver;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Domain\Security\ManagedSigningKey;
use Ucp\Sdk\Domain\Security\PublicSigningKey;
use Ucp\Sdk\Protocol\ProtocolPackRegistry;
use Ucp\Sdk\Protocol\Version\V20260408\ProtocolPack as ProtocolPack20260408;
use Ucp\Sdk\Protocol\Version\V20260825\ProtocolPack as ProtocolPack20260825;
use Ucp\Sdk\Repository\ManagedSigningKeyRepositoryInterface;
use Ucp\Sdk\Repository\Record\SigningKeyRecord;
use Ucp\Sdk\Service\ProfileBuilderInterface;
use Ucp\Sdk\Service\SigningKeyManagerInterface;
use Ucp\Sdk\Symfony\Bridge\PublishedSigningKeysResolver;

/**
 * @internal
 */
#[CoversClass(ServingNothingProfileListener::class)]
final class ServingNothingProfileListenerTest extends TestCase
{
    private UcpConfig $config;

    private ServingNothingProfileListener $listener;

    private \Closure $sdkController;

    protected function setUp(): void
    {
        $this->config = UcpConfig::fromArray(['active' => true]);
        $this->sdkController = static fn (): Response => new Response('served by the SDK');

        $configRepository = $this->createMock(UcpConfigRepositoryInterface::class);
        $configRepository->method('find')->with('sales-channel-id')->willReturnCallback(fn (): UcpConfig => $this->config);
        $configService = new UcpConfigService($configRepository, $this->createMock(LegacyConfigStoreInterface::class));

        $signingKeys = $this->createMock(ManagedSigningKeyRepositoryInterface::class);
        $signingKeys->method('active')->with('sales-channel-id')->willReturn([new SigningKeyRecord('key-1', 'public-pem', 'private-pem', 'ES256')]);
        $signingKeyManager = $this->createMock(SigningKeyManagerInterface::class);
        $signingKeyManager->method('toPublicKey')->willReturnCallback(
            static fn (ManagedSigningKey $key): PublicSigningKey => new PublicSigningKey($key->kid, $key->algorithm, $key->publicKeyPem, 'thumbprint', jwk: ['kid' => $key->kid]),
        );

        $ownHost = new SalesChannelDomainEntity();
        $ownHost->setId('domain-id');
        $ownHost->setSalesChannelId('sales-channel-id');
        $ownHost->setLanguageId('language-id');
        $ownHost->setCurrencyId('currency-id');
        $ownHost->setUrl('https://own-host.example');
        /** @var StaticEntityRepository<SalesChannelDomainCollection> $domainRepository */
        $domainRepository = new StaticEntityRepository([new SalesChannelDomainCollection([$ownHost])]);
        $domainResolver = new SalesChannelDomainResolver($domainRepository);

        $this->listener = new ServingNothingProfileListener(
            $domainResolver,
            $configService,
            new ProfilePreviewBuilder(
                new ShopwareRuntimeConfigResolver(RuntimeConfig::builder('https://bundle.example')->build(), new RequestSalesChannelResolver($domainResolver, new RequestStack()), $configService, new ShopwareVersionDetector('6.7.0.0')),
                $this->createMock(ProfileBuilderInterface::class),
                new ProtocolPackRegistry([new ProtocolPack20260825(), new ProtocolPack20260408()]),
                new PublishedSigningKeysResolver($signingKeys, $signingKeyManager),
            ),
        );
    }

    public function testASwitchedOffChannelPublishesAProfileWithEmptyRegistries(): void
    {
        $this->config = UcpConfig::fromArray(['active' => false]);
        $event = $this->controllerEvent('https://own-host.example/.well-known/ucp', ServingNothingProfileListener::PRIMARY_DISCOVERY_ROUTE);

        $this->listener->onController($event);

        $response = ($event->getController())();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        $body = (string) $response->getContent();
        self::assertStringContainsString('"services":{}', $body);
        self::assertStringContainsString('"capabilities":{}', $body);
        self::assertStringContainsString('"payment_handlers":{}', $body);
        $document = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertSame('2026-08-25', $document['ucp']['version']);
        self::assertSame([['kid' => 'key-1']], $document['keys']);
    }

    public function testAChannelThatServesSomethingIsLeftToTheSdk(): void
    {
        $event = $this->controllerEvent('https://own-host.example/.well-known/ucp', ServingNothingProfileListener::PRIMARY_DISCOVERY_ROUTE);

        $this->listener->onController($event);

        self::assertSame($this->sdkController, $event->getController());
    }

    public function testAVersionedLeafProfileIsLeftToTheSdk(): void
    {
        $this->config = UcpConfig::fromArray(['active' => false]);
        $event = $this->controllerEvent('https://own-host.example/.well-known/ucp/2026-04-08', 'ucp_discovery_2026_04_08');

        $this->listener->onController($event);

        self::assertSame($this->sdkController, $event->getController());
    }

    public function testAHostOfNoSalesChannelIsLeftToTheSdk(): void
    {
        $this->config = UcpConfig::fromArray(['active' => false]);
        $event = $this->controllerEvent('https://unknown-host.example/.well-known/ucp', ServingNothingProfileListener::PRIMARY_DISCOVERY_ROUTE);

        $this->listener->onController($event);

        self::assertSame($this->sdkController, $event->getController());
    }

    public function testItReplacesTheControllerAfterEveryOtherControllerListener(): void
    {
        self::assertSame([KernelEvents::CONTROLLER => ['onController', -1000]], ServingNothingProfileListener::getSubscribedEvents());
    }

    private function controllerEvent(string $uri, string $route): ControllerEvent
    {
        $request = Request::create($uri);
        $request->attributes->set('_route', $route);

        return new ControllerEvent($this->createMock(HttpKernelInterface::class), $this->sdkController, $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
