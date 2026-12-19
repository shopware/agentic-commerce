<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Setup;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\AgenticFiles\AgenticFilesCoreBridgeInterface;
use Swag\AgenticCommerce\Ucp\Admin\SigningKey\UcpSigningKeyService;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Config\Validation\Finding;
use Swag\AgenticCommerce\Ucp\Config\Validation\Severity;
use Swag\AgenticCommerce\Ucp\Config\Validation\UcpConfigValidator;

/**
 * Readiness is derived on every read: Ready once every storefront channel has UCP active.
 *
 * @internal
 */
#[Package('framework')]
final class UcpSetupOverviewProvider
{
    public const STATUS_SETUP_NEEDED = 'setup_needed';
    public const STATUS_READY = 'ready';
    public const STATUS_NO_STOREFRONT_CHANNELS = 'no_storefront_channels';

    public const CODE_CONFIG_UNREADABLE = 'config_unreadable';
    public const CODE_AI_FILE_DISABLED = 'ai_file_disabled';
    public const CODE_AI_FILE_MISSING = 'ai_file_missing';

    public function __construct(
        private readonly UcpSetupChannelLoader $channelLoader,
        private readonly UcpConfigService $configService,
        private readonly UcpSigningKeyService $signingKeyService,
        private readonly UcpConfigValidator $validator,
        private readonly AgenticFilesCoreBridgeInterface $agenticFilesCoreBridge,
    ) {
    }

    /**
     * @return array{
     *     status: string,
     *     storefrontSalesChannelCount: int,
     *     candidates: list<array{salesChannelId: string, name: string, salesChannelActive: bool, hints: list<array{severity: string, code: string}>}>,
     *     needsAttention: list<array{salesChannelId: string, name: string, findings: list<array<string, string>>}>
     * }
     */
    public function overview(Context $context): array
    {
        $channels = $this->channelLoader->storefrontChannels($context);
        $configs = $this->configs(array_keys($channels));

        $candidates = [];
        $needsAttention = [];
        $activeChannels = [];
        foreach ($channels as $id => $channel) {
            $config = $configs[$id] ?? null;
            if (null === $config) {
                $needsAttention[] = $this->attention($channel, [['severity' => 'error', 'code' => self::CODE_CONFIG_UNREADABLE]]);
                continue;
            }

            if ($config->active) {
                $activeChannels[$id] = [$channel, $config];
                continue;
            }

            $candidates[] = [
                'salesChannelId' => $id,
                'name' => $channel->name,
                'salesChannelActive' => $channel->active,
                'hints' => [
                    ...UcpSetupClassifier::domainHints($channel),
                    ...UcpSetupClassifier::channelHints($channel, UcpSetupClassifier::classify($config)),
                ],
            ];
        }

        $fileStates = $this->agenticFilesCoreBridge->describeForSalesChannels(array_keys($activeChannels));
        foreach ($activeChannels as $id => [$channel, $config]) {
            $findings = [
                ...$this->validatorFindings($channel, $config),
                ...$this->fileFindings($fileStates[$id] ?? []),
            ];
            if ([] !== $findings) {
                $needsAttention[] = $this->attention($channel, $findings);
            }
        }

        return [
            'status' => match (true) {
                [] === $channels => self::STATUS_NO_STOREFRONT_CHANNELS,
                [] === $candidates => self::STATUS_READY,
                default => self::STATUS_SETUP_NEEDED,
            },
            'storefrontSalesChannelCount' => \count($channels),
            'candidates' => $candidates,
            'needsAttention' => $needsAttention,
        ];
    }

    /**
     * One broken row must not take the page down, so a failing batch falls back to one read per channel.
     *
     * @param list<string> $salesChannelIds
     *
     * @return array<string, UcpConfig> unreadable configs are left out
     */
    private function configs(array $salesChannelIds): array
    {
        try {
            return $this->configService->getConfigs($salesChannelIds);
        } catch (\Throwable) {
        }

        $configs = [];
        foreach ($salesChannelIds as $salesChannelId) {
            try {
                $configs[$salesChannelId] = $this->configService->getConfig($salesChannelId);
            } catch (\Throwable) {
            }
        }

        return $configs;
    }

    /**
     * @return list<array<string, string>>
     */
    private function validatorFindings(UcpSetupChannel $channel, UcpConfig $config): array
    {
        $findings = $this->validator->validate(
            $channel->id,
            $channel->name,
            $config,
            $this->signingKeyService->all($channel->id),
            $channel->domains,
        );

        return array_values(array_map(
            UcpSetupPreparer::finding(...),
            array_filter($findings, static fn (Finding $finding): bool => Severity::Info !== $finding->severity),
        ));
    }

    /**
     * @param array<string, string> $fileStates
     *
     * @return list<array<string, string>>
     */
    private function fileFindings(array $fileStates): array
    {
        $findings = [];
        foreach ($fileStates as $fileName => $state) {
            if ('enabled' !== $state) {
                $findings[] = [
                    'severity' => 'warning',
                    'code' => 'disabled' === $state ? self::CODE_AI_FILE_DISABLED : self::CODE_AI_FILE_MISSING,
                    'file' => $fileName,
                ];
            }
        }

        return $findings;
    }

    /**
     * @param list<array<string, string>> $findings
     *
     * @return array{salesChannelId: string, name: string, findings: list<array<string, string>>}
     */
    private function attention(UcpSetupChannel $channel, array $findings): array
    {
        return ['salesChannelId' => $channel->id, 'name' => $channel->name, 'findings' => $findings];
    }
}
