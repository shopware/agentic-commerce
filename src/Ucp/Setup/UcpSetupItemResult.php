<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Setup;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class UcpSetupItemResult implements \JsonSerializable
{
    public const STATUS_PREPARED = 'prepared';
    public const STATUS_ALREADY_ACTIVE = 'already_active';
    public const STATUS_FAILED = 'failed';

    /**
     * @param list<array{severity: string, code: string, message?: string}> $findings
     * @param ?bool                                                         $ucpActive null when the stored config could not be read
     */
    private function __construct(
        public readonly string $salesChannelId,
        public readonly string $status,
        public readonly ?bool $ucpActive,
        public readonly array $findings,
    ) {
    }

    /**
     * @param list<array{severity: string, code: string, message?: string}> $findings
     */
    public static function done(string $salesChannelId, bool $wasActive, array $findings): self
    {
        return new self($salesChannelId, $wasActive ? self::STATUS_ALREADY_ACTIVE : self::STATUS_PREPARED, true, $findings);
    }

    public static function failed(string $salesChannelId, string $code, ?bool $ucpActive): self
    {
        return new self($salesChannelId, self::STATUS_FAILED, $ucpActive, [['severity' => 'error', 'code' => $code]]);
    }

    public function hasWarnings(): bool
    {
        foreach ($this->findings as $finding) {
            if ('info' !== $finding['severity']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{salesChannelId: string, status: string, ucpActive: ?bool, findings: list<array{severity: string, code: string, message?: string}>}
     */
    public function jsonSerialize(): array
    {
        return [
            'salesChannelId' => $this->salesChannelId,
            'status' => $this->status,
            'ucpActive' => $this->ucpActive,
            'findings' => $this->findings,
        ];
    }
}
