<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Command;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs one of the SDK's `ucp:signing-keys:*` commands for a Shopware sales channel.
 *
 * The SDK scopes signing keys by an opaque `--tenant`; in Shopware the tenant is the
 * sales-channel id. This command offers the SDK command's arguments and options, with
 * `--sales-channel` (an id or a name, with an interactive picker) in place of `--tenant`, and
 * hands the run to the SDK command with the resolved id as its tenant. Omitting the option
 * targets the default tenant.
 *
 * Each subclass decorates the SDK command service it wraps (see services.php), so the SDK's
 * own command is no longer registered under the same name.
 *
 * @internal
 */
#[Package('framework')]
abstract class AbstractSalesChannelSigningKeyCommand extends Command
{
    private const TENANT_OPTION = 'tenant';

    public function __construct(
        private readonly SalesChannelResolver $salesChannelResolver,
        private readonly Command $sdkCommand,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $sdkDefinition = $this->sdkCommand->getDefinition();

        $this->getDefinition()->addArguments($sdkDefinition->getArguments());
        $this->getDefinition()->addOptions(array_values(array_filter(
            $sdkDefinition->getOptions(),
            static fn (InputOption $option): bool => self::TENANT_OPTION !== $option->getName(),
        )));
        $this->addOption(
            'sales-channel',
            null,
            InputOption::VALUE_REQUIRED,
            'Sales channel id or name (omit to pick interactively / target the default tenant).',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $parameters = [];
        foreach ($this->sdkCommand->getDefinition()->getArguments() as $argument) {
            $value = $input->getArgument($argument->getName());
            if (null !== $value) {
                $parameters[$argument->getName()] = $value;
            }
        }

        foreach ($this->sdkCommand->getDefinition()->getOptions() as $option) {
            $value = self::TENANT_OPTION === $option->getName() ? null : $input->getOption($option->getName());
            if (null !== $value && false !== $value) {
                $parameters['--'.$option->getName()] = $value;
            }
        }

        $salesChannelId = $this->resolveSalesChannelId($input, $output);
        if (null !== $salesChannelId) {
            $parameters['--'.self::TENANT_OPTION] = $salesChannelId;
        }

        $sdkInput = new ArrayInput($parameters);
        $sdkInput->setInteractive($input->isInteractive());

        return $this->sdkCommand->run($sdkInput, $output);
    }

    private function resolveSalesChannelId(InputInterface $input, OutputInterface $output): ?string
    {
        $value = $input->getOption('sales-channel');
        $resolved = $this->salesChannelResolver->resolve(
            $input,
            new SymfonyStyle($input, $output),
            \is_string($value) ? $value : null,
            true,
        );

        if (false === $resolved) {
            // The resolver already printed the reason and the available channels.
            throw new RuntimeException('Could not resolve the requested sales channel.');
        }

        return $resolved;
    }
}
