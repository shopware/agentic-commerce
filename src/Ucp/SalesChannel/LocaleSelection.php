<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\SalesChannel;

/**
 * A language and a currency of the sales channel, each null when nothing selected one.
 *
 * @internal
 */
final class LocaleSelection
{
    public function __construct(
        public readonly ?string $languageId = null,
        public readonly ?string $currencyId = null,
    ) {
    }

    public function isEmpty(): bool
    {
        return null === $this->languageId && null === $this->currencyId;
    }

    /**
     * @return array<string, string> the `ContextSwitchRoute` parameters that store this selection
     */
    public function switchParameters(): array
    {
        $parameters = [];
        if (null !== $this->languageId) {
            $parameters['languageId'] = $this->languageId;
        }
        if (null !== $this->currencyId) {
            $parameters['currencyId'] = $this->currencyId;
        }

        return $parameters;
    }
}
