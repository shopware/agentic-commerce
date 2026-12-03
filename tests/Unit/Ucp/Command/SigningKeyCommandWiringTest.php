<?php

declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Command;

use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Command\UcpSigningKeyDeleteCommand;
use Swag\AgenticCommerce\Ucp\Command\UcpSigningKeyGenerateCommand;
use Swag\AgenticCommerce\Ucp\Command\UcpSigningKeyListCommand;
use Swag\AgenticCommerce\Ucp\Command\UcpSigningKeyRetireCommand;
use Swag\AgenticCommerce\Ucp\Command\UcpSigningKeyShowPublicCommand;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Ucp\Sdk\Symfony\Command\SigningKeyDeleteCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyGenerateCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyListCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyRetireCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyShowPublicCommand;
use Ucp\Sdk\Symfony\Command\StorageCleanupCommand;

/**
 * Each plugin signing-key command takes over the name of the SDK command it wraps, so a
 * console lists one `ucp:signing-keys:*` set, the sales-channel-aware one.
 *
 * @internal
 */
class SigningKeyCommandWiringTest extends TestCase
{
    private const PLUGIN_COMMAND_FOR_SDK_COMMAND = [
        SigningKeyGenerateCommand::class => UcpSigningKeyGenerateCommand::class,
        SigningKeyListCommand::class => UcpSigningKeyListCommand::class,
        SigningKeyShowPublicCommand::class => UcpSigningKeyShowPublicCommand::class,
        SigningKeyRetireCommand::class => UcpSigningKeyRetireCommand::class,
        SigningKeyDeleteCommand::class => UcpSigningKeyDeleteCommand::class,
    ];

    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();

        // The unit-test harness does not boot the UCP SDK bundle; its configuration is not under test.
        $this->container->registerExtension(new class extends Extension {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return 'ucp_sdk';
            }
        });
        // What FrameworkBundle does for every command service.
        $this->container->registerForAutoconfiguration(Command::class)->addTag('console.command');

        // What the SDK bundle registers: one tagged service per command, its class as the id.
        foreach ([...array_keys(self::PLUGIN_COMMAND_FOR_SDK_COMMAND), StorageCleanupCommand::class] as $sdkCommand) {
            $this->container->setDefinition($sdkCommand, (new Definition($sdkCommand))->addTag('console.command'));
        }

        (new PhpFileLoader($this->container, new FileLocator()))->load(__DIR__.'/../../../../src/Resources/config/services.php');
    }

    public function testEachSdkSigningKeyCommandNameRunsThePluginCommand(): void
    {
        $commandIds = $this->compiledCommandIds();

        foreach (self::PLUGIN_COMMAND_FOR_SDK_COMMAND as $sdkCommand => $pluginCommand) {
            $name = (new \ReflectionClass($sdkCommand))->getAttributes(AsCommand::class)[0]->newInstance()->name;
            static::assertSame($pluginCommand, $commandIds[$name] ?? null, \sprintf('%s must run %s', $name, $pluginCommand));
        }
    }

    public function testThePluginCommandWrapsTheSdkCommandItReplaces(): void
    {
        $this->compiledCommandIds();

        foreach (self::PLUGIN_COMMAND_FOR_SDK_COMMAND as $sdkCommand => $pluginCommand) {
            $inner = $this->container->getDefinition($pluginCommand)->getArgument('$sdkCommand');
            static::assertInstanceOf(Reference::class, $inner);
            static::assertSame($sdkCommand, $this->container->getDefinition((string) $inner)->getClass());
            static::assertFalse(
                $this->container->getDefinition((string) $inner)->hasTag('console.command'),
                \sprintf('%s must not stay a console command next to %s', $sdkCommand, $pluginCommand),
            );
        }
    }

    public function testTheOtherSdkCommandsStay(): void
    {
        $commandIds = $this->compiledCommandIds();

        static::assertSame(StorageCleanupCommand::class, $commandIds['ucp:storage:cleanup'] ?? null);
    }

    /**
     * @return array<string, string> command name => service id
     */
    private function compiledCommandIds(): array
    {
        // Shopware's own services, which other plugin services decorate, are not in this container.
        foreach ($this->container->getDefinitions() as $definition) {
            $decorated = $definition->getDecoratedService()[0] ?? null;
            if (null !== $decorated && !$this->container->has($decorated)) {
                $this->container->register($decorated, \stdClass::class);
            }
        }

        (new ResolveClassPass())->process($this->container);
        (new ResolveInstanceofConditionalsPass())->process($this->container);
        (new DecoratorServicePass())->process($this->container);
        (new AddConsoleCommandPass())->process($this->container);

        /** @var array<string, string> $commandIds */
        $commandIds = $this->container->getDefinition('console.command_loader')->getArgument(1);

        return $commandIds;
    }
}
