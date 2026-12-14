<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Setup;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Admin\SigningKey\UcpSigningKeyService;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Config\Validation\Finding;
use Swag\AgenticCommerce\Ucp\Config\Validation\UcpConfigValidator;

/**
 * Enables UCP on the selected storefront channels, one channel at a time, so one failure never stops the rest.
 *
 * @internal
 */
#[Package('framework')]
final class UcpSetupPreparer
{
    public const CODE_NOT_FOUND = 'not_found';
    public const CODE_NOT_ELIGIBLE = 'not_eligible';
    public const CODE_PREPARE_FAILED = 'prepare_failed';

    public function __construct(
        private readonly UcpSetupChannelLoader $channelLoader,
        private readonly UcpConfigService $configService,
        private readonly UcpSigningKeyService $signingKeyService,
        private readonly UcpConfigValidator $validator,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param list<string> $salesChannelIds lowercase hex ids, deduplicated
     *
     * @return list<UcpSetupItemResult>
     */
    public function prepare(array $salesChannelIds, Context $context): array
    {
        $channels = $this->channelLoader->storefrontChannels($context, $salesChannelIds);
        $missing = array_values(array_diff($salesChannelIds, array_keys($channels)));
        $existing = $this->channelLoader->existingIds($missing, $context);

        $results = [];
        foreach ($salesChannelIds as $salesChannelId) {
            $channel = $channels[$salesChannelId] ?? null;
            $results[] = null === $channel
                ? UcpSetupItemResult::failed($salesChannelId, \in_array($salesChannelId, $existing, true) ? self::CODE_NOT_ELIGIBLE : self::CODE_NOT_FOUND, null)
                : $this->prepareChannel($channel);
        }

        $this->logger?->info('UCP setup prepared sales channels.', [
            'requested' => \count($salesChannelIds),
            'failed' => \count(array_filter($results, static fn (UcpSetupItemResult $result): bool => UcpSetupItemResult::STATUS_FAILED === $result->status)),
        ]);

        return $results;
    }

    private function prepareChannel(UcpSetupChannel $channel): UcpSetupItemResult
    {
        try {
            // Read right before writing, so the decision rests on the stored state, legacy backfill included.
            $status = UcpSetupClassifier::classify($this->configService->getConfig($channel->id));
            $payload = UcpSetupStatus::Untuned === $status
                ? UcpSetupPayload::build(false, [], [], null)
                : ['active' => true];

            $config = $this->configService->saveConfig($payload, $channel->id);
            $findings = $this->validator->validate(
                $channel->id,
                $channel->name,
                $config,
                $this->signingKeyService->all($channel->id),
                $channel->domains,
            );

            return UcpSetupItemResult::done($channel->id, UcpSetupStatus::Active === $status, [
                ...UcpSetupClassifier::channelHints($channel, $status),
                ...array_map(self::finding(...), $findings),
            ]);
        } catch (\Throwable $exception) {
            $this->logger?->warning('UCP setup failed for a sales channel.', ['salesChannelId' => $channel->id, 'exception' => $exception]);

            return UcpSetupItemResult::failed(
                $channel->id,
                $exception instanceof HttpException ? $exception->getErrorCode() : self::CODE_PREPARE_FAILED,
                $this->activeStateOrNull($channel->id),
            );
        }
    }

    private function activeStateOrNull(string $salesChannelId): ?bool
    {
        try {
            return $this->configService->getConfig($salesChannelId)->active;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{severity: string, code: string, message: string}
     */
    public static function finding(Finding $finding): array
    {
        return [
            'severity' => strtolower($finding->severity->name),
            'code' => $finding->code,
            'message' => $finding->message,
        ];
    }
}
