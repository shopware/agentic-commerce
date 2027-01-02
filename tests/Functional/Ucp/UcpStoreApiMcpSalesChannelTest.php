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
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Capability\UcpCapabilityCatalog;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Symfony\Component\HttpFoundation\Response;

/**
 * A UCP tool called straight on `/store-api/_mcp` serves the sales channel of `sw-access-key`, not
 * the one the host of the request is a domain of.
 *
 * @internal
 */
final class UcpStoreApiMcpSalesChannelTest extends TestCase
{
    use UcpFlowTestBehaviour;

    private const DOMAIN_WITHOUT_UCP = 'http://headless.example';

    private string $productId;

    protected function setUp(): void
    {
        $detector = static::getContainer()->get(ShopwareVersionDetector::class);
        if (!$detector->supportsStoreApiMcp()) {
            static::markTestSkipped('Needs the Store API MCP endpoint.');
        }

        $this->configureUcpRuntime();
        static::getContainer()->get(UcpConfigService::class)->saveConfig(['enabledTransports' => ['rest', 'mcp']], $this->ucpSalesChannelId);
        $this->productId = $this->seedStorefrontProduct('Kernel Test Album');
    }

    public function testTheSalesChannelOfTheAccessKeyAnswersOnTheDomainOfAnotherSalesChannel(): void
    {
        $this->createSalesChannelWithoutUcp();

        $answer = $this->searchCatalog(self::DOMAIN_WITHOUT_UCP, $this->ucpSalesChannel()->getAccessKey());

        static::assertStringContainsString('Kernel Test Album', $answer);
    }

    public function testAnAccessKeyOfASalesChannelWithoutUcpIsRefusedOnTheDomainOfAUcpSalesChannel(): void
    {
        $answer = $this->searchCatalog($this->ucpDomain, $this->createSalesChannelWithoutUcp());

        static::assertStringContainsString('endpoint_not_found', $answer);
        static::assertStringNotContainsString('Kernel Test Album', $answer);
    }

    public function testASalesChannelWithoutADomainIsRefusedWithAMessageThatAsksForAProfileDomain(): void
    {
        $answer = $this->searchCatalog($this->ucpDomain, $this->createSalesChannelWithoutDomain(null));

        static::assertStringContainsString('endpoint_not_found', $answer);
        static::assertStringContainsString('--profile-domain=', $answer);
    }

    public function testASalesChannelWithoutADomainIsServedUnderItsProfileDomain(): void
    {
        $answer = $this->searchCatalog($this->ucpDomain, $this->createSalesChannelWithoutDomain('https://frontend.example'));

        static::assertStringContainsString('Kernel Test Album', $answer);
    }

    private function searchCatalog(string $origin, string $accessKey): string
    {
        $endpoint = $origin.'/store-api/_mcp';
        $server = [
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_SW_ACCESS_KEY' => $accessKey,
            'CONTENT_TYPE' => 'application/json',
        ];

        $initialize = $this->mcpRequest($endpoint, $server, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'ucp-store-api-mcp-test', 'version' => '1.0'],
            ],
        ]);
        static::assertSame(Response::HTTP_OK, $initialize->getStatusCode(), (string) $initialize->getContent());
        $sessionId = $initialize->headers->get('mcp-session-id');
        if (\is_string($sessionId)) {
            $server['HTTP_MCP_SESSION_ID'] = $sessionId;
        }

        $this->mcpRequest($endpoint, $server, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $call = $this->mcpRequest($endpoint, $server, [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'search_catalog',
                'arguments' => [
                    'meta' => ['ucp-agent' => ['profile' => $this->ucpDomain.'/.well-known/ucp']],
                    'catalog' => ['query' => 'Kernel'],
                ],
            ],
        ]);
        static::assertSame(Response::HTTP_OK, $call->getStatusCode(), (string) $call->getContent());

        return (string) $call->getContent();
    }

    /**
     * @param array<string, string> $server
     * @param array<string, mixed>  $message
     */
    private function mcpRequest(string $endpoint, array $server, array $message): Response
    {
        $this->browser->getCookieJar()->clear();
        $this->browser->request('POST', $endpoint, [], [], $server, json_encode($message, \JSON_THROW_ON_ERROR));

        return $this->browser->getResponse();
    }

    private function ucpSalesChannel(): SalesChannelEntity
    {
        $criteria = new Criteria([$this->ucpSalesChannelId]);
        $criteria->addAssociation('domains');
        $salesChannel = static::getContainer()->get('sales_channel.repository')
            ->search($criteria, Context::createDefaultContext())
            ->getEntities()
            ->first();
        static::assertInstanceOf(SalesChannelEntity::class, $salesChannel);

        return $salesChannel;
    }

    private function createSalesChannelWithoutDomain(?string $profileDomain): string
    {
        $ucpSalesChannel = $this->ucpSalesChannel();
        $salesChannelId = Uuid::randomHex();
        $accessKey = AccessKeyHelper::generateAccessKey('sales-channel');

        static::getContainer()->get('sales_channel.repository')->create([[
            'id' => $salesChannelId,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_API,
            'name' => 'Headless without a domain',
            'accessKey' => $accessKey,
            'active' => true,
            'languageId' => $ucpSalesChannel->getLanguageId(),
            'languages' => [['id' => $ucpSalesChannel->getLanguageId()]],
            'currencyId' => $ucpSalesChannel->getCurrencyId(),
            'currencies' => [['id' => $ucpSalesChannel->getCurrencyId()]],
            'paymentMethodId' => $ucpSalesChannel->getPaymentMethodId(),
            'shippingMethodId' => $ucpSalesChannel->getShippingMethodId(),
            'countryId' => $ucpSalesChannel->getCountryId(),
            'navigationCategoryId' => $ucpSalesChannel->getNavigationCategoryId(),
            'customerGroupId' => $ucpSalesChannel->getCustomerGroupId(),
        ]], Context::createDefaultContext());
        $this->switchOnStoreApiMcp($salesChannelId);
        static::getContainer()->get('product_visibility.repository')->create([[
            'productId' => $this->productId,
            'salesChannelId' => $salesChannelId,
            'visibility' => 30,
        ]], Context::createDefaultContext());
        static::getContainer()->get(UcpConfigService::class)->saveConfig([
            'active' => true,
            'enabledCapabilities' => UcpCapabilityCatalog::defaultConfigKeys(),
            'enabledTransports' => ['rest', 'mcp'],
            'signaturePolicy' => 'log',
            'profileDomain' => $profileDomain,
        ], $salesChannelId);

        return $accessKey;
    }

    private function createSalesChannelWithoutUcp(): string
    {
        $ucpSalesChannel = $this->ucpSalesChannel();
        $salesChannelId = Uuid::randomHex();
        $accessKey = AccessKeyHelper::generateAccessKey('sales-channel');

        static::getContainer()->get('sales_channel.repository')->create([[
            'id' => $salesChannelId,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_API,
            'name' => 'Headless without UCP',
            'accessKey' => $accessKey,
            'active' => true,
            'languageId' => $ucpSalesChannel->getLanguageId(),
            'languages' => [['id' => $ucpSalesChannel->getLanguageId()]],
            'currencyId' => $ucpSalesChannel->getCurrencyId(),
            'currencies' => [['id' => $ucpSalesChannel->getCurrencyId()]],
            'paymentMethodId' => $ucpSalesChannel->getPaymentMethodId(),
            'shippingMethodId' => $ucpSalesChannel->getShippingMethodId(),
            'countryId' => $ucpSalesChannel->getCountryId(),
            'navigationCategoryId' => $ucpSalesChannel->getNavigationCategoryId(),
            'customerGroupId' => $ucpSalesChannel->getCustomerGroupId(),
            'domains' => [[
                'url' => self::DOMAIN_WITHOUT_UCP,
                'languageId' => $ucpSalesChannel->getLanguageId(),
                'currencyId' => $ucpSalesChannel->getCurrencyId(),
                'snippetSetId' => $ucpSalesChannel->getDomains()?->first()?->getSnippetSetId(),
            ]],
        ]], Context::createDefaultContext());
        $this->switchOnStoreApiMcp($salesChannelId);
        static::getContainer()->get(UcpConfigService::class)->saveConfig(['active' => false], $salesChannelId);

        return $accessKey;
    }

    /**
     * From 6.7.18.0 core answers /store-api/_mcp only for sales channels that switch it on.
     */
    private function switchOnStoreApiMcp(string $salesChannelId): void
    {
        static::getContainer()->get(SystemConfigService::class)->set('core.mcp.storeApiEnabled', true, $salesChannelId);
    }
}
