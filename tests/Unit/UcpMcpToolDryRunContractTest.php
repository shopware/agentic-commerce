<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use Composer\InstalledVersions;
use Mcp\Capability\Attribute\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Swag\AgenticCommerce\Ucp\Mcp\UcpMcpToolset;
use Swag\AgenticCommerce\Ucp\UcpProtocol;

/**
 * Pins which UCP MCP tools declare `dryRun`.
 *
 * An eval harness classifies a tool mechanically: one whose inputSchema declares
 * `dryRun` is called with `dryRun: true` forced on, anything else that mutates is
 * never called and gets graded on tool name alone. The schema is generated from the
 * `__invoke` signature, so this asserts the signatures directly — a new tool, or a
 * dropped parameter, fails here instead of silently downgrading the suite to
 * selection-only grading.
 *
 * @internal
 */
final class UcpMcpToolDryRunContractTest extends TestCase
{
    private const TOOL_NAMESPACE = 'Swag\\AgenticCommerce\\Ucp\\Mcp\\Tool\\';

    /**
     * @return iterable<string, array{string}>
     */
    public static function mutatingToolProvider(): iterable
    {
        foreach ([
            'UcpCartCreateTool',
            'UcpCartUpdateTool',
            'UcpCartCancelTool',
            'UcpCheckoutCreateTool',
            'UcpCheckoutUpdateTool',
            'UcpCheckoutCancelTool',
        ] as $tool) {
            yield $tool => [$tool];
        }
    }

    /**
     * Mutating tools whose dry run is a rolled-back transaction, which therefore default to the
     * preview. The checkout tools are not among them: see checkoutToolProvider().
     *
     * @return iterable<string, array{string}>
     */
    public static function previewByDefaultToolProvider(): iterable
    {
        foreach (['UcpCartCreateTool', 'UcpCartUpdateTool', 'UcpCartCancelTool'] as $tool) {
            yield $tool => [$tool];
        }
    }

    /**
     * The checkout binding defines each tool as doing what it names -- `create_checkout` "Create a
     * checkout session" (`shopping/checkout/mcp.md`, "Tools") -- and an agent following it sends no
     * `dryRun`, so a dry run has to be asked for.
     *
     * @return iterable<string, array{string}>
     */
    public static function checkoutToolProvider(): iterable
    {
        foreach (['UcpCheckoutCreateTool', 'UcpCheckoutUpdateTool', 'UcpCheckoutCancelTool'] as $tool) {
            yield $tool => [$tool];
        }
    }

    /**
     * Mutating, but without `dryRun`: an eval harness never calls them.
     *
     * @return iterable<string, array{string}>
     */
    public static function notDryRunnableToolProvider(): iterable
    {
        yield 'UcpCheckoutCompleteTool' => ['UcpCheckoutCompleteTool'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readOnlyToolProvider(): iterable
    {
        foreach ([
            'UcpCartGetTool',
            'UcpCatalogLookupTool',
            'UcpCatalogSearchTool',
            'UcpCheckoutGetTool',
            'UcpOrderGetTool',
        ] as $tool) {
            yield $tool => [$tool];
        }
    }

    #[DataProvider('mutatingToolProvider')]
    #[Test]
    public function testMutatingToolsDeclareAnOptionalBooleanDryRun(string $tool): void
    {
        $parameter = $this->parameters($tool)['dryRun'] ?? null;

        self::assertNotNull($parameter, \sprintf('%s mutates state and must declare a dryRun parameter.', $tool));

        $type = $parameter->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertSame('bool', $type->getName(), 'dryRun must be a bool so the generated schema declares a boolean.');
        self::assertTrue($parameter->isDefaultValueAvailable(), 'dryRun must be optional.');
    }

    #[DataProvider('previewByDefaultToolProvider')]
    #[Test]
    public function testCartToolsPreviewUnlessTheAgentCommits(string $tool): void
    {
        self::assertTrue($this->parameters($tool)['dryRun']->getDefaultValue());
    }

    #[DataProvider('checkoutToolProvider')]
    #[Test]
    public function testCheckoutToolsCommitUnlessTheAgentAsksForADryRun(string $tool): void
    {
        self::assertFalse($this->parameters($tool)['dryRun']->getDefaultValue());
    }

    /**
     * Completing runs Shopware's payment handling and order flows, whose outbound effects a rollback
     * does not recall, and the kernel cannot preview an operation without running it.
     */
    #[DataProvider('notDryRunnableToolProvider')]
    #[Test]
    public function testCompletionDeclaresNoDryRunBecauseARollbackCannotRecallAPayment(string $tool): void
    {
        self::assertArrayNotHasKey('dryRun', $this->parameters($tool));
    }

    #[DataProvider('mutatingToolProvider')]
    #[Test]
    public function testDryRunIsTheLastParameterSoAddingItDidNotReorderTheSchema(string $tool): void
    {
        $names = array_keys($this->parameters($tool));

        self::assertSame('dryRun', end($names));
    }

    /**
     * Tools on the SDK v1 kernel. Their arguments are the UCP MCP binding's, which is what the kernel
     * reads from the request.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function bindingToolProvider(): iterable
    {
        yield 'search_catalog' => ['UcpCatalogSearchTool', 'search_catalog'];
        yield 'lookup_catalog' => ['UcpCatalogLookupTool', 'lookup_catalog'];
        yield 'create_cart' => ['UcpCartCreateTool', 'create_cart'];
        yield 'get_cart' => ['UcpCartGetTool', 'get_cart'];
        yield 'update_cart' => ['UcpCartUpdateTool', 'update_cart'];
        yield 'cancel_cart' => ['UcpCartCancelTool', 'cancel_cart'];
        yield 'create_checkout' => ['UcpCheckoutCreateTool', 'create_checkout'];
        yield 'get_checkout' => ['UcpCheckoutGetTool', 'get_checkout'];
        yield 'update_checkout' => ['UcpCheckoutUpdateTool', 'update_checkout'];
        yield 'complete_checkout' => ['UcpCheckoutCompleteTool', 'complete_checkout'];
        yield 'cancel_checkout' => ['UcpCheckoutCancelTool', 'cancel_checkout'];
        yield 'get_order' => ['UcpOrderGetTool', 'get_order'];
    }

    /**
     * The pinned `mcp.openrpc.json` is the specification's own parameter list, so the signature is
     * compared with that file rather than with a copy kept here. `dryRun` is the plugin's addition.
     */
    #[DataProvider('bindingToolProvider')]
    #[Test]
    public function testToolsTakeTheArgumentsTheUcpMcpBindingNames(string $tool, string $method): void
    {
        $names = array_values(array_diff(array_keys($this->parameters($tool)), ['dryRun']));

        self::assertSame($this->bindingParameters($method), $names);
    }

    /**
     * An `array` parameter is a JSON array to the schema generator unless the `Schema` attribute
     * says otherwise; the binding's `meta` and resource bodies are objects.
     */
    #[DataProvider('bindingToolProvider')]
    #[Test]
    public function testObjectArgumentsAreAdvertisedAsObjects(string $tool): void
    {
        $method = new \ReflectionMethod(self::TOOL_NAMESPACE.$tool, '__invoke');
        $attributes = $method->getAttributes(Schema::class);
        self::assertCount(1, $attributes);
        $properties = $attributes[0]->getArguments()['properties'];

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);

            if ('array' === $type->getName()) {
                self::assertFalse($parameter->isOptional(), \sprintf('%s: the binding requires "%s".', $tool, $parameter->getName()));
                self::assertSame('object', $properties[$parameter->getName()]['type'] ?? null, \sprintf('%s: "%s" must be advertised as an object.', $tool, $parameter->getName()));
            }
        }

        self::assertSame(UcpMcpToolset::META_SCHEMA, $properties['meta']);
    }

    #[DataProvider('readOnlyToolProvider')]
    #[Test]
    public function testReadOnlyToolsDoNotDeclareDryRun(string $tool): void
    {
        self::assertArrayNotHasKey(
            'dryRun',
            $this->parameters($tool),
            \sprintf('%s does not mutate state, so a dryRun parameter would only confuse an agent.', $tool),
        );
    }

    #[Test]
    public function testEveryToolInTheNamespaceIsClassified(): void
    {
        $classified = [];
        foreach ([...self::mutatingToolProvider(), ...self::notDryRunnableToolProvider(), ...self::readOnlyToolProvider()] as $row) {
            $classified[] = $row[0];
        }

        // UcpMcpToolContext is a shared helper, not a tool, and falls outside this glob by name.
        $files = glob(__DIR__.'/../../src/Ucp/Mcp/Tool/*Tool.php');
        self::assertNotFalse($files);

        $found = array_map(static fn (string $file): string => basename($file, '.php'), $files);

        sort($classified);
        sort($found);

        self::assertSame($classified, $found, 'A tool was added or removed without updating this contract.');
    }

    /**
     * A tool passes on what UcpMcpToolContext builds: a `McpToolResult` where core has it (6.7.16.0),
     * the legacy `{"success": …}` string before. A tool narrowed to either type breaks the other lines.
     */
    #[DataProvider('mutatingToolProvider')]
    #[DataProvider('notDryRunnableToolProvider')]
    #[DataProvider('readOnlyToolProvider')]
    #[Test]
    public function testEveryToolReturnsAToolResultOrTheLegacyString(string $tool): void
    {
        $type = (new \ReflectionMethod(self::TOOL_NAMESPACE.$tool, '__invoke'))->getReturnType();

        self::assertInstanceOf(\ReflectionUnionType::class, $type);
        $names = array_map(static fn (\ReflectionType $member): string => $member instanceof \ReflectionNamedType ? $member->getName() : (string) $member, $type->getTypes());
        sort($names);
        self::assertSame([McpToolResult::class, 'string'], $names);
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

    /**
     * @return list<string>
     */
    private function bindingParameters(string $method): array
    {
        $core = InstalledVersions::getInstallPath('ucp-php-sdk/core');
        self::assertIsString($core);
        $document = json_decode((string) file_get_contents($core.'/resources/schema/pinned/'.UcpProtocol::VERSION.'/services/shopping/mcp.openrpc.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['methods'] ?? null);

        foreach ($document['methods'] as $definition) {
            if (\is_array($definition) && $method === ($definition['name'] ?? null) && \is_array($definition['params'] ?? null)) {
                return array_values(array_map(static fn (array $parameter): string => $parameter['name'], $definition['params']));
            }
        }

        self::fail(\sprintf('The %s OpenRPC document defines no "%s".', UcpProtocol::VERSION, $method));
    }
}
