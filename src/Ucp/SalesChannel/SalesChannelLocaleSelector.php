<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\SalesChannel;

use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\Currency\SalesChannel\AbstractCurrencyRoute;
use Shopware\Core\System\Language\SalesChannel\AbstractLanguageRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\Request;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * Maps the buyer's language and currency hints to what the sales channel offers, through the Store
 * API routes that list it. A hint the channel does not offer selects nothing.
 *
 * @internal
 */
#[Package('checkout')]
final class SalesChannelLocaleSelector
{
    public function __construct(
        private readonly AbstractLanguageRoute $languageRoute,
        private readonly AbstractCurrencyRoute $currencyRoute,
    ) {
    }

    public function requested(?LocalePreference $preference, SalesChannelContext $context): LocaleSelection
    {
        if (null === $preference || $preference->isEmpty()) {
            return new LocaleSelection();
        }

        return new LocaleSelection(
            null !== $preference->language ? $this->languageByTags([$preference->language], $context) : null,
            null !== $preference->currency ? $this->currencyByIsoCode($preference->currency, $context) : null,
        );
    }

    /**
     * `Accept-Language` over REST; `sw-language-id` and `sw-currency-id` on `/store-api/_mcp`, as
     * the Store API reads them.
     */
    public function fromHeaders(RequestContext $request, SalesChannelContext $context): LocaleSelection
    {
        if (Transport::Rest === $request->transport) {
            $tags = self::acceptedLanguageTags($request->header('Accept-Language'));

            return new LocaleSelection([] !== $tags ? $this->languageByTags($tags, $context) : null);
        }

        if (Transport::Mcp !== $request->transport
            || RequestSalesChannelResolver::STORE_API_MCP_PATH !== parse_url($request->request->absoluteUri, \PHP_URL_PATH)) {
            return new LocaleSelection();
        }

        $languageId = self::id($request->header(PlatformRequest::HEADER_LANGUAGE_ID));
        $currencyId = self::id($request->header(PlatformRequest::HEADER_CURRENCY_ID));

        return new LocaleSelection(
            null !== $languageId && \array_key_exists($languageId, $this->languageCodes($context)) ? $languageId : null,
            null !== $currencyId && \array_key_exists($currencyId, $this->currencyCodes($context)) ? $currencyId : null,
        );
    }

    /**
     * An exact match of the tag first, then a language with the same primary subtag, preferring
     * the one in use and then the channel's default.
     *
     * @param list<string> $tags in the buyer's order of preference
     */
    private function languageByTags(array $tags, SalesChannelContext $context): ?string
    {
        $codes = $this->languageCodes($context);

        foreach ($tags as $tag) {
            $tag = strtolower(str_replace('_', '-', $tag));
            $exact = array_search($tag, $codes, true);
            if (\is_string($exact)) {
                return $exact;
            }

            $primary = explode('-', $tag)[0];
            foreach ($codes as $languageId => $code) {
                if (explode('-', $code)[0] === $primary) {
                    return $languageId;
                }
            }
        }

        return null;
    }

    private function currencyByIsoCode(string $isoCode, SalesChannelContext $context): ?string
    {
        $currencyId = array_search(strtoupper($isoCode), $this->currencyCodes($context), true);

        return \is_string($currencyId) ? $currencyId : null;
    }

    /**
     * @return array<string, string> lower-case locale code by language id: the language in use, the channel default, then by code
     */
    private function languageCodes(SalesChannelContext $context): array
    {
        $codes = [];
        foreach ($this->languageRoute->load(new Request(), $context, (new Criteria())->addAssociation('locale'))->getLanguages() as $language) {
            $code = $language->getTranslationCode()?->getCode() ?? $language->getLocale()?->getCode();
            if (null !== $code) {
                $codes[$language->getId()] = strtolower($code);
            }
        }

        asort($codes);
        $preferred = [];
        foreach ([$context->getLanguageId(), $context->getSalesChannel()->getLanguageId()] as $languageId) {
            if (isset($codes[$languageId])) {
                $preferred[$languageId] = $codes[$languageId];
            }
        }

        return $preferred + $codes;
    }

    /**
     * @return array<string, string> upper-case ISO 4217 code by currency id
     */
    private function currencyCodes(SalesChannelContext $context): array
    {
        $codes = [];
        foreach ($this->currencyRoute->load(new Request(), $context, new Criteria())->getCurrencies() as $currency) {
            $codes[$currency->getId()] = strtoupper($currency->getIsoCode());
        }

        return $codes;
    }

    /**
     * @return list<string>
     */
    private static function acceptedLanguageTags(?string $header): array
    {
        if (null === $header || '' === trim($header)) {
            return [];
        }

        $tags = [];
        foreach (AcceptHeader::fromString($header)->all() as $item) {
            if ($item->getQuality() > 0 && '*' !== $item->getValue()) {
                $tags[] = $item->getValue();
            }
        }

        return $tags;
    }

    private static function id(?string $header): ?string
    {
        $id = strtolower(trim((string) $header));

        return 1 === preg_match('/^[0-9a-f]{32}$/', $id) ? $id : null;
    }
}
