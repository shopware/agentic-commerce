<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Functional\Mcp;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\AgenticCommerce\Compatibility\ShopwareVersionDetector;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * A UCP tool called directly on `/store-api/_mcp` must be refused on a sales channel that does not
 * serve UCP over MCP.
 *
 * Every Store API connection can reach the UCP tools: core's `shopware-tool-search` lists them on
 * any channel, whatever toolsets the channel exposes, and invites the client to call them by name.
 * Only the `/ucp/mcp` proxy checks the channel's transports, and a direct connection skips it. What
 * keeps such a call out is the SDK's transport gate, fed by the per-channel runtime configuration
 * that leaves MCP out unless the channel enables it.
 *
 * The refusal is `endpoint_not_found`, which a channel that cannot be resolved at all also answers.
 * The last test therefore shows that the same call gets past the gate once the channel enables MCP,
 * so the refusals above are the transport gate and not a setup that serves nothing.
 *
 * @internal
 */
final class UcpToolCallTransportGateTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const ACCEPT = 'application/json, text/event-stream';

    private KernelBrowser $browser;

    private string $baseUrl;

    private string $salesChannelId;

    private string $accessKey;

    protected function setUp(): void
    {
        $kernelVersion = static::getContainer()->getParameter('kernel.shopware_version');
        if (!(new ShopwareVersionDetector(null, \is_string($kernelVersion) ? $kernelVersion : null))->supportsStoreApiMcp()) {
            self::markTestSkipped('Needs the Store API MCP endpoint.');
        }

        $this->browser = KernelLifecycleManager::createBrowser($this->getKernel());
        $this->baseUrl = rtrim((string) EnvironmentHelper::getVariable('APP_URL'), '/');

        $channel = static::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT LOWER(HEX(sc.id)) AS id, sc.access_key FROM sales_channel sc
             JOIN sales_channel_domain d ON d.sales_channel_id = sc.id
             WHERE d.url = :url LIMIT 1',
            ['url' => $this->baseUrl],
        );
        self::assertIsArray($channel, \sprintf('Expected a storefront sales-channel domain at APP_URL (%s).', $this->baseUrl));
        $this->salesChannelId = $channel['id'];
        $this->accessKey = $channel['access_key'];

        // From 6.7.18.0 core answers /store-api/_mcp only for sales channels that switch it on.
        static::getContainer()->get(SystemConfigService::class)->set('core.mcp.storeApiEnabled', true, $this->salesChannelId);
    }

    public function testAUcpToolIsRefusedOnAChannelThatServesUcpOverRestOnly(): void
    {
        $this->saveUcpConfig(active: true, transports: ['rest']);

        self::assertSame('endpoint_not_found', $this->callSearchCatalog());
    }

    public function testAUcpToolIsRefusedOnAChannelWithoutUcp(): void
    {
        $this->saveUcpConfig(active: false, transports: ['rest', 'mcp']);

        self::assertSame('endpoint_not_found', $this->callSearchCatalog());
    }

    public function testAUcpToolPassesTheTransportGateOnAChannelThatServesUcpOverMcp(): void
    {
        $this->saveUcpConfig(active: true, transports: ['rest', 'mcp']);

        $code = $this->callSearchCatalog();

        // The agent profile is not on an allowed host, so a later stage refuses the call. Which one
        // does not matter here, only that it is not the transport gate.
        self::assertNotSame('', $code);
        self::assertNotSame('endpoint_not_found', $code);
    }

    /**
     * @param list<string> $transports
     */
    private function saveUcpConfig(bool $active, array $transports): void
    {
        static::getContainer()->get(UcpConfigService::class)->saveConfig([
            'active' => $active,
            'enabledCapabilities' => ['catalog'],
            'enabledTransports' => $transports,
            'signaturePolicy' => 'off',
        ], $this->salesChannelId);
    }

    /**
     * Opens a fresh Store API MCP session with the channel's own access key, calls `search_catalog`
     * by name without enabling any toolset, and returns the UCP error code of the tool result.
     */
    private function callSearchCatalog(): string
    {
        $server = ['HTTP_SW_ACCESS_KEY' => $this->accessKey, 'HTTP_ACCEPT' => self::ACCEPT];

        $initialize = $this->post([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'ucp-transport-gate-test', 'version' => '1.0'],
            ],
        ], $server);
        self::assertSame(Response::HTTP_OK, $initialize->getStatusCode(), (string) $initialize->getContent());

        $sessionId = $initialize->headers->get('mcp-session-id');
        if (\is_string($sessionId)) {
            $server['HTTP_MCP_SESSION_ID'] = $sessionId;
        }

        $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $server);

        $call = $this->post([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'search_catalog',
                'arguments' => [
                    'meta' => ['ucp-agent' => ['profile' => 'https://agent.invalid/profile.json']],
                    'catalog' => ['query' => 'shirt'],
                ],
            ],
        ], $server);
        self::assertSame(Response::HTTP_OK, $call->getStatusCode(), (string) $call->getContent());

        return $this->toolErrorCode((string) $call->getContent());
    }

    /**
     * @param array<string, mixed>  $message
     * @param array<string, string> $server
     */
    private function post(array $message, array $server): Response
    {
        $this->browser->request('POST', $this->baseUrl.'/store-api/_mcp', [], [], $server + ['CONTENT_TYPE' => 'application/json'], json_encode($message, \JSON_THROW_ON_ERROR));

        return $this->browser->getResponse();
    }

    /**
     * The UCP code of a failed tool result: in `structuredContent` where core has `McpToolResult`,
     * else in the JSON text the plugin returns instead. The answer is a JSON object or SSE frames.
     */
    private function toolErrorCode(string $body): string
    {
        $message = json_decode($body, true);
        if (!\is_array($message)) {
            foreach (explode("\n", $body) as $line) {
                if (str_starts_with($line, 'data:')) {
                    $frame = json_decode(trim(substr($line, 5)), true);
                    if (\is_array($frame) && isset($frame['result'])) {
                        $message = $frame;
                    }
                }
            }
        }

        $result = \is_array($message) ? ($message['result'] ?? null) : null;
        self::assertIsArray($result, $body);

        $code = $result['structuredContent']['error']['code'] ?? null;
        if (null === $code) {
            $text = json_decode((string) ($result['content'][0]['text'] ?? ''), true);
            $code = \is_array($text) ? ($text['error']['code'] ?? null) : null;
        }
        self::assertIsString($code, $body);

        return $code;
    }
}
