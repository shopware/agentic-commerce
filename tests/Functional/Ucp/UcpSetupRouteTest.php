<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Functional\Ucp;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The setup wizard's routes through the real kernel: ACL, request validation and the stored result.
 *
 * @internal
 */
final class UcpSetupRouteTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    public function testAnEditorPreparesAStorefrontWithTheUcpSetupDefaults(): void
    {
        $salesChannelId = $this->createSalesChannel(Defaults::SALES_CHANNEL_TYPE_STOREFRONT);
        $browser = $this->createClient(null, false, true, [], ['ucp.editor']);

        $browser->request('GET', '/api/_admin/ucp/setup');
        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $overview = json_decode((string) $browser->getResponse()->getContent(), true);
        static::assertContains($salesChannelId, array_column($overview['data']['candidates'], 'salesChannelId'));

        $browser->request('POST', '/api/_admin/ucp/setup/prepare', [], [], [], json_encode(['salesChannelIds' => [$salesChannelId]], \JSON_THROW_ON_ERROR));
        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $prepared = json_decode((string) $browser->getResponse()->getContent(), true);
        static::assertSame('prepared', $prepared['data']['results'][0]['status']);

        $config = static::getContainer()->get(UcpConfigService::class)->getConfig($salesChannelId);
        static::assertTrue($config->active);
        static::assertSame('listed', $config->platformPolicy);
        static::assertSame('strict', $config->signaturePolicy);
    }

    public function testAViewerCanNeitherReadNorPrepare(): void
    {
        $salesChannelId = $this->createSalesChannel(Defaults::SALES_CHANNEL_TYPE_STOREFRONT);
        $browser = $this->createClient(null, false, true, [], ['ucp.viewer']);

        $browser->request('GET', '/api/_admin/ucp/setup');
        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode());

        $browser->request('POST', '/api/_admin/ucp/setup/prepare', [], [], [], json_encode(['salesChannelIds' => [$salesChannelId]], \JSON_THROW_ON_ERROR));
        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode());
        static::assertFalse(static::getContainer()->get(UcpConfigService::class)->getConfig($salesChannelId)->active);
    }

    public function testAHeadlessChannelIsRefusedPerItem(): void
    {
        $salesChannelId = $this->createSalesChannel(Defaults::SALES_CHANNEL_TYPE_API);
        $browser = $this->createClient(null, false, true, [], ['ucp.editor']);

        $browser->request('POST', '/api/_admin/ucp/setup/prepare', [], [], [], json_encode(['salesChannelIds' => [$salesChannelId]], \JSON_THROW_ON_ERROR));

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());
        $prepared = json_decode((string) $browser->getResponse()->getContent(), true);
        static::assertSame([['severity' => 'error', 'code' => 'not_eligible']], $prepared['data']['results'][0]['findings']);
        static::assertFalse(static::getContainer()->get(UcpConfigService::class)->getConfig($salesChannelId)->active);
    }

    public function testExtraRequestFieldsAreRefused(): void
    {
        $browser = $this->createClient(null, false, true, [], ['ucp.editor']);

        $browser->request('POST', '/api/_admin/ucp/setup/prepare', [], [], [], json_encode(['salesChannelIds' => [Uuid::randomHex()], 'platformPolicy' => 'all'], \JSON_THROW_ON_ERROR));

        static::assertSame(Response::HTTP_BAD_REQUEST, $browser->getResponse()->getStatusCode());
        static::assertStringContainsString('SWAG_AGENTIC_COMMERCE__UCP_SETUP_INVALID_PAYLOAD', (string) $browser->getResponse()->getContent());
    }

    private function createSalesChannel(string $typeId): string
    {
        $connection = static::getContainer()->get(Connection::class);
        $template = $connection->fetchAssociative('SELECT * FROM sales_channel LIMIT 1');
        static::assertIsArray($template, 'The test database must have a sales channel.');
        $id = Uuid::randomHex();
        $template['id'] = Uuid::fromHexToBytes($id);
        $template['type_id'] = Uuid::fromHexToBytes($typeId);
        $template['access_key'] = Uuid::randomHex();
        $connection->insert('sales_channel', $template);

        return $id;
    }
}
