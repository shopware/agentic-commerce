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
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Symfony\Component\HttpFoundation\Response;

/** @internal */
final class UcpStoreApiMcpSalesChannelTest extends TestCase
{
    use UcpFlowTestBehaviour;

    /** Core reads `?toolsets=ucp` on the Store API endpoint from this version on. */
    private const CONNECT_TIME_TOOLSETS_VERSION = '6.7.15.0';

    private const DOMAIN_WITHOUT_UCP = 'http://headless.example';

    public function testTheSalesChannelOfTheAccessKeyAnswersOnTheDomainOfAnotherSalesChannel(): void
    {
        $this->requireConnectTimeToolsets();
        $this->configureUcpRuntime();
        $this->enableTransports(['rest', 'mcp'], $this->ucpSalesChannelId);
        $this->seedStorefrontProduct('Kernel Test Album');
        $this->createHeadlessSalesChannel();

        $answer = $this->searchCatalog(self::DOMAIN_WITHOUT_UCP, $this->ucpSalesChannel()->getAccessKey());

        static::assertStringContainsString('Kernel Test Album', $answer);
    }

    public function testAnAccessKeyOfASalesChannelWithoutUcpIsRefusedOnTheDomainOfAUcpSalesChannel(): void
    {
        $this->requireConnectTimeToolsets();
        $this->configureUcpRuntime();
        $this->seedStorefrontProduct('Kernel Test Album');

        $answer = $this->searchCatalog($this->ucpDomain, $this->createHeadlessSalesChannel());

        static::assertStringContainsString('UCP is not active for the sales channel of this access key.', $answer);
        static::assertStringNotContainsString('Kernel Test Album', $answer);
    }

    public function testAnAccessKeyOfASalesChannelWithTheMcpTransportOffIsRefused(): void
    {
        $this->requireConnectTimeToolsets();
        $this->configureUcpRuntime();
        $this->enableTransports(['rest'], $this->ucpSalesChannelId);
        $this->seedStorefrontProduct('Kernel Test Album');

        $answer = $this->searchCatalog($this->ucpDomain, $this->ucpSalesChannel()->getAccessKey());

        static::assertStringContainsString('The UCP MCP transport is not active for the sales channel of this access key.', $answer);
        static::assertStringNotContainsString('Kernel Test Album', $answer);
    }

    public function testAnAccessKeyOfASalesChannelWithoutADomainIsRefused(): void
    {
        $this->requireConnectTimeToolsets();
        $this->configureUcpRuntime();
        $headlessSalesChannelId = Uuid::randomHex();
        $accessKey = $this->createHeadlessSalesChannel($headlessSalesChannelId, domainUrl: null);
        $this->enableTransports(['rest', 'mcp'], $headlessSalesChannelId);

        $answer = $this->searchCatalog($this->ucpDomain, $accessKey);

        static::assertStringContainsString('UCP needs a domain, and the sales channel of this access key has none.', $answer);
    }

    /**
     * @param list<string> $transports
     */
    private function enableTransports(array $transports, string $salesChannelId): void
    {
        static::getContainer()->get(UcpConfigService::class)->saveConfig(['active' => true, 'enabledTransports' => $transports], $salesChannelId);
    }

    private function requireConnectTimeToolsets(): void
    {
        $detector = static::getContainer()->get(ShopwareVersionDetector::class);
        if (!$detector->supportsStoreApiMcp() || version_compare($detector->currentVersion(), self::CONNECT_TIME_TOOLSETS_VERSION, '<')) {
            static::markTestSkipped(\sprintf('Needs the Store API MCP endpoint on Shopware %s or newer.', self::CONNECT_TIME_TOOLSETS_VERSION));
        }
    }

    private function searchCatalog(string $origin, string $accessKey): string
    {
        $endpoint = $origin.'/store-api/_mcp?toolsets=ucp';
        $server = [
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_SW_ACCESS_KEY' => $accessKey,
            'HTTP_UCP_AGENT' => \sprintf('platform; profile="%s/.well-known/ucp"', $this->ucpDomain),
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
        static::assertIsString($sessionId);
        $server['HTTP_MCP_SESSION_ID'] = $sessionId;

        $this->mcpRequest($endpoint, $server, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

        $call = $this->mcpRequest($endpoint, $server, [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'search_catalog', 'arguments' => ['query' => 'Kernel']],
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

    private function createHeadlessSalesChannel(?string $id = null, ?string $domainUrl = self::DOMAIN_WITHOUT_UCP): string
    {
        $ucpSalesChannel = $this->ucpSalesChannel();
        $accessKey = AccessKeyHelper::generateAccessKey('sales-channel');

        static::getContainer()->get('sales_channel.repository')->create([[
            'id' => $id ?? Uuid::randomHex(),
            'typeId' => Defaults::SALES_CHANNEL_TYPE_API,
            'name' => 'Headless',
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
            'domains' => null === $domainUrl ? [] : [[
                'url' => $domainUrl,
                'languageId' => $ucpSalesChannel->getLanguageId(),
                'currencyId' => $ucpSalesChannel->getCurrencyId(),
                'snippetSetId' => $ucpSalesChannel->getDomains()?->first()?->getSnippetSetId(),
            ]],
        ]], Context::createDefaultContext());

        return $accessKey;
    }
}
