<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Ucp\Sdk\Service\ProtocolValidatorInterface;

/**
 * The checkout half of UcpMcpToolDryRunContractTest, split off while the checkout tools still run
 * on SDK 0.0.x. Porting them to the SDK v1 kernel replaces `payload` with the binding's `checkout`
 * argument (UcpMcpToolDryRunContractTest::bindingToolProvider()), and the completion tool's own
 * request validation has to be decided again for v1.
 *
 * @internal
 */
final class UcpMcpCheckoutToolContractTest extends TestCase
{
    private const TOOL_NAMESPACE = 'Swag\\AgenticCommerce\\Ucp\\Mcp\\Tool\\';

    /**
     * @return iterable<string, array{string}>
     */
    public static function payloadCarryingToolProvider(): iterable
    {
        foreach ([
            'UcpCheckoutCreateTool',
            'UcpCheckoutUpdateTool',
            // checkout.complete requires a `payment` object per UCP, so this tool
            // needs somewhere to put it. Without a payload parameter every commit
            // failed with `$.payment is required` and no order could be placed.
            'UcpCheckoutCompleteTool',
        ] as $tool) {
            yield $tool => [$tool];
        }
    }

    #[DataProvider('payloadCarryingToolProvider')]
    #[Test]
    public function testToolsWithARequestBodyAcceptAnObjectPayload(string $tool): void
    {
        $parameter = $this->parameters($tool)['payload'] ?? null;

        self::assertNotNull($parameter, \sprintf('%s sends a UCP request body and must expose it as a payload parameter.', $tool));

        $type = $parameter->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertSame('array', $type->getName());
        self::assertTrue($parameter->isDefaultValueAvailable(), 'payload must be optional.');
        self::assertSame([], $parameter->getDefaultValue());

        $method = new \ReflectionMethod(self::TOOL_NAMESPACE.$tool, '__invoke');
        $attributes = $method->getAttributes(\Mcp\Capability\Attribute\Schema::class);
        self::assertCount(1, $attributes);
        $schema = $attributes[0]->getArguments()['properties']['payload'];
        self::assertSame('object', $schema['type']);
        self::assertInstanceOf(\stdClass::class, $schema['default']);
    }

    /**
     * Every other mutating tool previews by running the operation in a rolled-back transaction,
     * so its payload meets the same validation a commit would. `complete_checkout` cannot --
     * completion POSTs an `order.created` webhook and a rollback does not recall an HTTP request
     * -- so it previews through the read-only `checkout.get` path, which never looks at the
     * payload. It therefore has to validate the request itself, or an invalid payment object
     * previews clean and fails on commit, which is what dryRun exists to prevent.
     *
     * This pins the dependency, not the call: `ShoppingOperationExecutor` is final, so the tool
     * cannot be built with a mock and `preview()` cannot be reached from a unit test.
     */
    #[Test]
    public function testTheCompletionToolValidatesItsOwnRequestBecauseItsPreviewCannot(): void
    {
        $constructor = (new \ReflectionClass(self::TOOL_NAMESPACE.'UcpCheckoutCompleteTool'))->getConstructor();
        self::assertNotNull($constructor);

        $types = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType) {
                $types[] = $type->getName();
            }
        }

        self::assertContains(ProtocolValidatorInterface::class, $types);
    }

    /**
     * @return array<string, \ReflectionParameter>
     */
    private function parameters(string $tool): array
    {
        $parameters = [];
        foreach ((new \ReflectionMethod(self::TOOL_NAMESPACE.$tool, '__invoke'))->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = $parameter;
        }

        return $parameters;
    }
}
