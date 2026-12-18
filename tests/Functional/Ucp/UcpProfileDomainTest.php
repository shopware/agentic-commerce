<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Functional\Ucp;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Storefront\Framework\Routing\Exception\SalesChannelMappingException;
use Swag\AgenticCommerce\Ucp\Capability\UcpCapabilityCatalog;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\HttpFoundation\Response;

/**
 * A sales channel without a domain is served on the host of its UCP profile domain, which its
 * frontend forwards to Shopware: the request's host maps back to the channel through it.
 *
 * @internal
 */
final class UcpProfileDomainTest extends TestCase
{
    use UcpFlowTestBehaviour;

    private const PROFILE_DOMAIN = 'https://frontend.profile-domain.example';

    private string $productId;

    protected function setUp(): void
    {
        $this->configureUcpRuntime();
        $this->productId = $this->seedStorefrontProduct('Kernel Test Album');
        // The resolver cache outlives the rolled back transaction of an earlier test.
        static::getContainer()->get('cache.object')->invalidateTags([SalesChannelDomainResolver::CACHE_TAG]);
    }

    public function testTheProfileOfASalesChannelWithoutADomainIsServedOnItsProfileDomain(): void
    {
        $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN);

        $profile = $this->get(self::PROFILE_DOMAIN.'/.well-known/ucp');

        static::assertSame(Response::HTTP_OK, $profile->getStatusCode(), (string) $profile->getContent());
        $this->assertEveryEndpointIsOnTheProfileDomain($this->decode($profile));
    }

    public function testTheProfileOfAnOlderVersionIsServedOnTheProfileDomain(): void
    {
        $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN);

        $profile = $this->get(self::PROFILE_DOMAIN.'/.well-known/ucp/2026-04-08');

        static::assertSame(Response::HTTP_OK, $profile->getStatusCode(), (string) $profile->getContent());
        $this->assertEveryEndpointIsOnTheProfileDomain($this->decode($profile));
    }

    public function testASalesChannelWithoutADomainThatServesNothingPublishesAnEmptyProfileOnItsProfileDomain(): void
    {
        $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN, []);

        $profile = $this->get(self::PROFILE_DOMAIN.'/.well-known/ucp');

        static::assertSame(Response::HTTP_OK, $profile->getStatusCode(), (string) $profile->getContent());
        static::assertArrayHasKey('ucp', $this->decode($profile));
        static::assertStringNotContainsString('"endpoint"', (string) $profile->getContent());
    }

    public function testTheRestEndpointTheProfileAdvertisesAnswersOnTheProfileDomain(): void
    {
        $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN);

        $this->browser->getCookieJar()->clear();
        $this->browser->request('POST', self::PROFILE_DOMAIN.'/ucp/v1/catalog/search', [], [], [
            'HTTP_UCP_AGENT' => \sprintf('profile="%s/.well-known/ucp"', $this->ucpDomain),
            'HTTP_IDEMPOTENCY_KEY' => 'it-'.Uuid::randomHex(),
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['query' => 'Kernel'], \JSON_THROW_ON_ERROR));
        $search = $this->browser->getResponse();

        static::assertSame(Response::HTTP_OK, $search->getStatusCode(), (string) $search->getContent());
        static::assertStringContainsString('Kernel Test Album', (string) $search->getContent());
    }

    public function testTheA2aAgentCardIsServedOnTheProfileDomain(): void
    {
        $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN, transports: ['rest', 'a2a']);

        $card = $this->get(self::PROFILE_DOMAIN.'/.well-known/agent-card.json');

        static::assertSame(Response::HTTP_OK, $card->getStatusCode(), (string) $card->getContent());
        static::assertStringStartsWith(self::PROFILE_DOMAIN.'/', (string) ($this->decode($card)['url'] ?? ''));
    }

    public function testTheOAuthMetadataOfIdentityLinkingIsServedOnTheProfileDomain(): void
    {
        $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN, [...UcpCapabilityCatalog::defaultConfigKeys(), UcpCapabilityCatalog::CONFIG_IDENTITY_LINKING]);

        $metadata = $this->get(self::PROFILE_DOMAIN.'/.well-known/oauth-authorization-server');

        static::assertSame(Response::HTTP_OK, $metadata->getStatusCode(), (string) $metadata->getContent());
        static::assertSame(self::PROFILE_DOMAIN, $this->decode($metadata)['issuer'] ?? null);
    }

    public function testAChangedProfileDomainIsServedOnTheNewHostOnly(): void
    {
        $salesChannelId = $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN);
        // Another URL than below, which the HTTP cache keeps for a minute.
        static::assertSame(Response::HTTP_OK, $this->get(self::PROFILE_DOMAIN.'/.well-known/ucp/2026-08-25')->getStatusCode());

        static::getContainer()->get(UcpConfigService::class)->saveConfig(['profileDomain' => 'https://moved.profile-domain.example'], $salesChannelId);

        $this->assertRefusedAsTheHostOfNoSalesChannel(self::PROFILE_DOMAIN.'/.well-known/ucp');
        static::assertSame(Response::HTTP_OK, $this->get('https://moved.profile-domain.example/.well-known/ucp')->getStatusCode());
    }

    public function testAProfileDomainTwoSalesChannelsConfigureIsServedForNeither(): void
    {
        $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN);
        $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN);

        $this->assertRefusedAsTheHostOfNoSalesChannel(self::PROFILE_DOMAIN.'/.well-known/ucp');
    }

    public function testOnlyTheUcpRoutesAreServedOnTheProfileDomain(): void
    {
        $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN);

        $this->assertRefusedAsTheHostOfNoSalesChannel(self::PROFILE_DOMAIN.'/account/login');
    }

    public function testADomainOfASalesChannelWinsOverTheProfileDomainOfAnother(): void
    {
        // Catalog only, where the sales channel of the domain also serves checkout.
        $this->createSalesChannelWithoutDomain($this->ucpDomain, [UcpCapabilityCatalog::CONFIG_CATALOG]);

        $profile = $this->get($this->ucpDomain.'/.well-known/ucp');

        static::assertSame(Response::HTTP_OK, $profile->getStatusCode(), (string) $profile->getContent());
        static::assertStringContainsString('"dev.ucp.shopping.checkout"', (string) $profile->getContent());
    }

    public function testTheProfileDomainOfASalesChannelInMaintenanceAnswersServiceUnavailable(): void
    {
        $salesChannelId = $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN);
        $this->setMaintenance($salesChannelId, true);

        $profile = $this->get(self::PROFILE_DOMAIN.'/.well-known/ucp');

        $this->assertServiceUnavailable($profile);
    }

    public function testTheRestEndpointOfASalesChannelInMaintenanceAnswersServiceUnavailable(): void
    {
        $salesChannelId = $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN);
        $this->setMaintenance($salesChannelId, true);

        $this->assertServiceUnavailable($this->searchCatalog());
    }

    public function testAClientOnTheMaintenanceAllowlistIsServedOnTheProfileDomain(): void
    {
        $salesChannelId = $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN);
        // The browser's client address.
        $this->setMaintenance($salesChannelId, true, ['127.0.0.1']);

        $profile = $this->get(self::PROFILE_DOMAIN.'/.well-known/ucp/2026-04-08');

        static::assertSame(Response::HTTP_OK, $profile->getStatusCode(), (string) $profile->getContent());
    }

    public function testTurningMaintenanceOnAndOffTakesEffectOnTheProfileDomainAtOnce(): void
    {
        $salesChannelId = $this->createSalesChannelWithoutDomain(self::PROFILE_DOMAIN);
        // A POST, which the HTTP cache never answers, so only the maintenance state decides.
        static::assertSame(Response::HTTP_OK, $this->searchCatalog()->getStatusCode());

        $this->setMaintenance($salesChannelId, true);
        $this->assertServiceUnavailable($this->searchCatalog());

        $this->setMaintenance($salesChannelId, false);
        static::assertSame(Response::HTTP_OK, $this->searchCatalog()->getStatusCode());
    }

    private function searchCatalog(): Response
    {
        $this->browser->getCookieJar()->clear();
        $this->browser->request('POST', self::PROFILE_DOMAIN.'/ucp/v1/catalog/search', [], [], [
            'HTTP_UCP_AGENT' => \sprintf('profile="%s/.well-known/ucp"', $this->ucpDomain),
            'HTTP_IDEMPOTENCY_KEY' => 'it-'.Uuid::randomHex(),
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['query' => 'Kernel'], \JSON_THROW_ON_ERROR));

        return $this->browser->getResponse();
    }

    private function get(string $url): Response
    {
        $this->browser->getCookieJar()->clear();
        $this->browser->request('GET', $url);

        return $this->browser->getResponse();
    }

    /**
     * Shopware 6.5 lets the Storefront's exception out of its kernel, 6.6 renders its domain mapping
     * page with 200 and later versions with 400, in debug mode as a help page.
     */
    private function assertRefusedAsTheHostOfNoSalesChannel(string $url): void
    {
        try {
            $response = $this->get($url);
        } catch (SalesChannelMappingException) {
            return;
        }

        static::assertMatchesRegularExpression('/Sales Channel Not Found|Domain Mapping Misconfiguration Help/', (string) $response->getContent());
    }

    private function assertServiceUnavailable(Response $response): void
    {
        static::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame('service_unavailable', $this->decode($response)['code'] ?? null);
        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    /**
     * @param list<string>|null $ipAllowlist
     */
    private function setMaintenance(string $salesChannelId, bool $maintenance, ?array $ipAllowlist = null): void
    {
        // The allowlist field exists from 6.7.13 on, where the deprecated one is only its fallback.
        $allowlistField = property_exists(SalesChannelEntity::class, 'maintenanceIpAllowlist') ? 'maintenanceIpAllowlist' : 'maintenanceIpWhitelist';

        static::getContainer()->get('sales_channel.repository')->update([[
            'id' => $salesChannelId,
            'maintenance' => $maintenance,
            $allowlistField => $ipAllowlist,
        ]], Context::createDefaultContext());
    }

    /**
     * @param array<string, mixed> $profile
     */
    private function assertEveryEndpointIsOnTheProfileDomain(array $profile): void
    {
        $endpoints = [];
        array_walk_recursive($profile, static function (mixed $value, string|int $key) use (&$endpoints): void {
            if ('endpoint' === $key && \is_string($value)) {
                $endpoints[] = $value;
            }
        });

        static::assertNotSame([], $endpoints, (string) json_encode($profile));
        foreach ($endpoints as $endpoint) {
            static::assertStringStartsWith(self::PROFILE_DOMAIN.'/', $endpoint);
        }
    }

    private function ucpSalesChannel(): SalesChannelEntity
    {
        $salesChannel = static::getContainer()->get('sales_channel.repository')
            ->search(new Criteria([$this->ucpSalesChannelId]), Context::createDefaultContext())
            ->getEntities()
            ->first();
        static::assertInstanceOf(SalesChannelEntity::class, $salesChannel);

        return $salesChannel;
    }

    /**
     * @param list<string>|null $capabilities null for the defaults
     * @param list<string>      $transports
     */
    private function createSalesChannelWithoutDomain(string $profileDomain, ?array $capabilities = null, array $transports = ['rest']): string
    {
        $ucpSalesChannel = $this->ucpSalesChannel();
        $salesChannelId = Uuid::randomHex();

        static::getContainer()->get('sales_channel.repository')->create([[
            'id' => $salesChannelId,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_API,
            'name' => 'Headless without a domain',
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'active' => true,
            'languageId' => $ucpSalesChannel->getLanguageId(),
            'languages' => [['id' => $ucpSalesChannel->getLanguageId()]],
            'currencyId' => $ucpSalesChannel->getCurrencyId(),
            'currencies' => [['id' => $ucpSalesChannel->getCurrencyId()]],
            'paymentMethodId' => $ucpSalesChannel->getPaymentMethodId(),
            'paymentMethods' => [['id' => $ucpSalesChannel->getPaymentMethodId()]],
            'shippingMethodId' => $ucpSalesChannel->getShippingMethodId(),
            'shippingMethods' => [['id' => $ucpSalesChannel->getShippingMethodId()]],
            'countryId' => $ucpSalesChannel->getCountryId(),
            'countries' => [['id' => $ucpSalesChannel->getCountryId()]],
            'navigationCategoryId' => $ucpSalesChannel->getNavigationCategoryId(),
            'customerGroupId' => $ucpSalesChannel->getCustomerGroupId(),
        ]], Context::createDefaultContext());
        static::getContainer()->get('product_visibility.repository')->create([[
            'productId' => $this->productId,
            'salesChannelId' => $salesChannelId,
            'visibility' => 30,
        ]], Context::createDefaultContext());
        static::getContainer()->get(UcpConfigService::class)->saveConfig([
            'active' => true,
            'enabledCapabilities' => $capabilities ?? UcpCapabilityCatalog::defaultConfigKeys(),
            'enabledTransports' => $transports,
            'signaturePolicy' => 'log',
            'profileDomain' => $profileDomain,
        ], $salesChannelId);

        return $salesChannelId;
    }
}
