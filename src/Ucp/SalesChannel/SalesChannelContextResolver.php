<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\SalesChannel;

use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Shopware\Core\System\SalesChannel\SalesChannel\AbstractContextSwitchRoute;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Ucp\Sdk\Kernel\RequestContext;

/**
 * Language and currency, first match wins: the request's UCP `context`, the one an earlier UCP
 * `context` stored for the token, the request headers, the matched domain, the channel default.
 *
 * @see docs/sdk-v1-decisions-log.md, section "Language and currency"
 *
 * @internal
 */
final class SalesChannelContextResolver
{
    public function __construct(
        private readonly RequestSalesChannelResolver $salesChannelResolver,
        private readonly SalesChannelContextServiceInterface $contextService,
        private readonly SalesChannelContextPersister $contextPersister,
        private readonly SalesChannelLocaleSelector $localeSelector,
        private readonly AbstractContextSwitchRoute $contextSwitchRoute,
    ) {
    }

    /**
     * The language and currency `$preference` selects are stored for the token with core's context
     * switch, so the cart keeps them on the requests that follow.
     */
    public function resolve(string $token, RequestContext $requestContext, ?LocalePreference $preference = null): SalesChannelContext
    {
        return $this->resolveContext($token, $requestContext, $preference, true);
    }

    /**
     * For a token used by this request only: nothing is stored for it.
     */
    public function resolveTransient(string $token, RequestContext $requestContext, ?LocalePreference $preference = null): SalesChannelContext
    {
        return $this->resolveContext($token, $requestContext, $preference, false);
    }

    public function resolveSalesChannel(RequestContext $requestContext): SalesChannelResolution
    {
        return $this->requireResolution($requestContext);
    }

    private function resolveContext(string $token, RequestContext $requestContext, ?LocalePreference $preference, bool $store): SalesChannelContext
    {
        $resolution = $this->requireResolution($requestContext);
        $payload = $this->contextPersister->load($token, $resolution->salesChannelId);
        $customerId = self::storedId($payload, SalesChannelContextService::CUSTOMER_ID);
        $storedLanguageId = self::storedId($payload, SalesChannelContextService::LANGUAGE_ID);
        $context = $this->build($resolution, $token, $customerId, $storedLanguageId ?? $resolution->languageId, $resolution->currencyId);

        $requested = $this->localeSelector->requested($preference, $context);
        $headers = $this->localeSelector->fromHeaders($requestContext, $context);
        // Core lets a currency stored for the token win over the currency parameter, on every
        // version; only 6.7 has a parameter that overrides it. Storing is the cross-version way.
        $languageId = $requested->languageId ?? $storedLanguageId ?? $headers->languageId;
        $currencyId = $requested->currencyId ?? $headers->currencyId;

        if ($store && $this->differsFromStored($requested, $payload)) {
            $this->contextSwitchRoute->switchContext(new RequestDataBag($requested->switchParameters()), $context);
        } elseif ((null === $languageId || $languageId === $context->getLanguageId()) && (null === $currencyId || $currencyId === $context->getCurrencyId())) {
            return $context;
        }

        return $this->build($resolution, $token, $customerId, $languageId ?? $resolution->languageId, $currencyId ?? $resolution->currencyId);
    }

    private function build(SalesChannelResolution $resolution, string $token, ?string $customerId, ?string $languageId, ?string $currencyId): SalesChannelContext
    {
        return $this->contextService->get(new SalesChannelContextServiceParameters(
            $resolution->salesChannelId,
            $token,
            $languageId,
            $currencyId,
            $resolution->domainId,
            null,
            $customerId,
        ));
    }

    private function requireResolution(RequestContext $requestContext): SalesChannelResolution
    {
        // The same lookup ShopwareRuntimeConfigResolver made for this request, on the same public
        // URI, so the context is built for the channel the runtime config was. Not the base URI:
        // a configured profile domain replaces it and need not be a sales channel domain.
        $absoluteUri = $requestContext->request->absoluteUri;
        $resolution = $this->salesChannelResolver->resolve($absoluteUri);

        if (null !== $resolution) {
            return $resolution;
        }

        throw new \RuntimeException(\sprintf('Could not resolve a Shopware sales channel for "%s".', $absoluteUri));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function differsFromStored(LocaleSelection $requested, array $payload): bool
    {
        foreach ($requested->switchParameters() as $key => $id) {
            if (self::storedId($payload, $key) !== $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function storedId(array $payload, string $key): ?string
    {
        $id = $payload[$key] ?? null;

        return \is_string($id) && '' !== $id ? $id : null;
    }
}
