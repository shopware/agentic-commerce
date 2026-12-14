<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\SalesChannel;

use Ucp\Sdk\Domain\Common\Context;

/**
 * The buyer's `context.language` (BCP 47) and `context.currency` (ISO 4217) of a UCP request.
 *
 * @internal
 */
final class LocalePreference
{
    public function __construct(
        public readonly ?string $language = null,
        public readonly ?string $currency = null,
    ) {
    }

    public static function fromContext(?Context $context): self
    {
        return new self(self::text($context?->language), self::text($context?->currency));
    }

    /**
     * The checkout commands carry `context` as the decoded wire object.
     *
     * @param array<string, mixed>|null $context
     */
    public static function fromCheckoutContext(?array $context): self
    {
        $context ??= [];

        return new self(self::text($context['language'] ?? null), self::text($context['currency'] ?? null));
    }

    public function isEmpty(): bool
    {
        return null === $this->language && null === $this->currency;
    }

    private static function text(mixed $value): ?string
    {
        return \is_string($value) && '' !== trim($value) ? trim($value) : null;
    }
}
