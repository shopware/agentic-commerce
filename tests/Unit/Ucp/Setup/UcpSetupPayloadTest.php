<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Setup;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Setup\UcpSetupPayload;

/**
 * @internal
 */
#[CoversClass(UcpSetupPayload::class)]
class UcpSetupPayloadTest extends TestCase
{
    public function testProductionSetupAdmitsOnlyTheGivenAgentHosts(): void
    {
        $payload = UcpSetupPayload::build(false, ['agent.example', 'agent.example'], ['shop.example'], null);

        static::assertSame([
            'active' => true,
            'idempotencyRequired' => true,
            'platformPolicy' => 'listed',
            'signaturePolicy' => 'strict',
            'platformAllowlist' => ['agent.example'],
            'agentAllowlist' => ['agent.example'],
            'remoteProfileAllowlist' => ['agent.example'],
        ], $payload);
    }

    public function testProductionSetupWithoutAgentHostsWritesEmptyAllowlists(): void
    {
        $payload = UcpSetupPayload::build(false, [], ['shop.example'], '');

        static::assertSame([], $payload['platformAllowlist']);
        static::assertSame([], $payload['agentAllowlist']);
        static::assertSame([], $payload['remoteProfileAllowlist']);
        static::assertArrayNotHasKey('enabledCapabilities', $payload);
    }

    public function testDevSetupLogsSignaturesAndAdmitsLocalhostAndTheShopsOwnHosts(): void
    {
        $payload = UcpSetupPayload::build(true, ['agent.example'], ['shop.example', 'localhost'], null);

        static::assertSame('log', $payload['signaturePolicy']);
        static::assertSame(['localhost', 'shop.example', 'agent.example'], $payload['platformAllowlist']);
        static::assertSame($payload['platformAllowlist'], $payload['agentAllowlist']);
        static::assertSame($payload['platformAllowlist'], $payload['remoteProfileAllowlist']);
    }

    public function testCapabilitiesAreTakenFromACommaSeparatedList(): void
    {
        $payload = UcpSetupPayload::build(false, [], [], ' catalog, cart ,,');

        static::assertSame(['catalog', 'cart'], $payload['enabledCapabilities']);
    }

    public function testAnUnknownCapabilityKeyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown capability key(s) teleport');

        UcpSetupPayload::build(false, [], [], 'catalog,teleport');
    }
}
