<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\SalesChannel;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Storefront\Framework\Routing\RequestTransformer;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * @phpstan-type DomainCandidate array{id: string, salesChannelId: string, url: string, languageId: string|null, currencyId: string|null}
 *
 * @internal
 */
final class SalesChannelDomainResolver
{
    public const CACHE_TAG = 'swag-agentic-commerce.sales-channel-domain-resolver';

    private const CACHE_KEY_PREFIX = 'swag-agentic-commerce.sales-channel-domain-resolver.';

    private const PROFILE_DOMAINS_CACHE_KEY = self::CACHE_KEY_PREFIX.'profile-domains';

    /**
     * @param EntityRepository<SalesChannelDomainCollection> $domainRepository
     * @param ?UcpConfigRepositoryInterface                  $configRepository null resolves sales channel domains only
     */
    public function __construct(
        private readonly EntityRepository $domainRepository,
        private readonly ?TagAwareCacheInterface $cache = null,
        private readonly ?UcpConfigRepositoryInterface $configRepository = null,
    ) {
    }

    /**
     * A sales channel domain first. Only when none matches, the UCP profile domain a sales channel
     * configures, so a channel without a domain is served on the host its frontend forwards.
     *
     * @see docs/shopware-version-differences.md
     */
    public function resolveByAbsoluteUri(string $absoluteUri, ?Context $context = null): ?SalesChannelResolution
    {
        $requestUrls = self::normalizedUrlVariants($absoluteUri);
        if ([] === $requestUrls) {
            return null;
        }

        return $this->resolveFromNormalizedRequestUrls($requestUrls, $this->hostVariantsFromUri($absoluteUri), $context)
            ?? $this->resolveByProfileDomain($requestUrls);
    }

    /**
     * Lower-case scheme and host with its IDN variants, no default port, a trailing slash.
     *
     * @return list<string>
     */
    public static function normalizedUrlVariants(string $url): array
    {
        $scheme = parse_url($url, \PHP_URL_SCHEME);
        $host = parse_url($url, \PHP_URL_HOST);

        if (!\is_string($scheme) || '' === $scheme || !\is_string($host) || '' === $host) {
            return [];
        }

        $port = parse_url($url, \PHP_URL_PORT);
        $path = (string) (parse_url($url, \PHP_URL_PATH) ?: '/');

        return self::normalizedUrls($scheme, $host, \is_int($port) ? $port : null, $path);
    }

    public function resolveByBaseUri(string $baseUri, ?Context $context = null): ?SalesChannelResolution
    {
        return $this->resolveByAbsoluteUri($baseUri, $context);
    }

    public function resolveByRequest(Request $request, ?Context $context = null): ?SalesChannelResolution
    {
        return $this->resolveByAbsoluteUri(self::absoluteRequestUri($request), $context);
    }

    /**
     * Core's RequestTransformer strips a domain's path prefix from the request URI, so the URI the
     * request reports would match `https://shop.example/de` to the host's root domain.
     */
    public static function absoluteRequestUri(Request $request): string
    {
        $originalRequestUri = $request->attributes->get(RequestTransformer::ORIGINAL_REQUEST_URI);
        if (!\is_string($originalRequestUri) || '' === $originalRequestUri) {
            return $request->getUri();
        }

        return $request->getSchemeAndHttpHost().$originalRequestUri;
    }

    public function resolveByHostAndPath(string $host, string $path = '/', ?Context $context = null): ?SalesChannelResolution
    {
        $absoluteUri = 'http://'.$host.('' !== $path && '/' === $path[0] ? $path : '/'.$path);
        $hostVariants = $this->hostVariantsFromUri($absoluteUri);
        if ([] === $hostVariants) {
            return null;
        }

        $path = self::normalizePath($path);
        $bestMatch = null;
        $bestLength = -1;

        foreach ($this->loadDomainCandidates($hostVariants, $context ?? Context::createDefaultContext()) as $candidate) {
            $domainHost = parse_url($candidate['url'], \PHP_URL_HOST);
            if (!\is_string($domainHost) || !\in_array(strtolower($domainHost), $hostVariants, true)) {
                continue;
            }

            $domainPath = self::normalizePath((string) (parse_url($candidate['url'], \PHP_URL_PATH) ?: '/'));
            $normalizedDomainPath = rtrim($domainPath, '/').'/';
            $normalizedRequestPath = rtrim($path, '/').'/';
            if ('/' !== $normalizedDomainPath && !str_starts_with($normalizedRequestPath, $normalizedDomainPath)) {
                continue;
            }

            if (\strlen($normalizedDomainPath) <= $bestLength) {
                continue;
            }

            $bestMatch = $this->resolutionFromCandidate($candidate);
            $bestLength = \strlen($normalizedDomainPath);
        }

        return $bestMatch;
    }

    /**
     * The domain of a sales channel for a request that addresses the channel without naming one of
     * its domains: the external storefront, then the language and currency asked for (else the
     * channel defaults), then the oldest. Null when the channel has none.
     *
     * @see docs/shopware-version-differences.md
     */
    public function resolveDomainOf(string $salesChannelId, ?string $languageId = null, ?string $currencyId = null, ?Context $context = null): ?SalesChannelResolution
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('salesChannelId', $salesChannelId))
            ->addAssociation('salesChannel')
            ->addSorting(new FieldSorting('createdAt'), new FieldSorting('id'));

        $chosen = null;
        $chosenRank = -1;
        foreach ($this->domainRepository->search($criteria, $context ?? Context::createDefaultContext())->getEntities() as $domain) {
            $candidate = $this->candidateFromDomain($domain);
            $rank = self::rank($domain, $languageId, $currencyId);
            if (null !== $candidate && $rank > $chosenRank) {
                $chosen = $candidate;
                $chosenRank = $rank;
            }
        }

        return null !== $chosen ? $this->resolutionFromCandidate($chosen) : null;
    }

    private static function rank(SalesChannelDomainEntity $domain, ?string $languageId, ?string $currencyId): int
    {
        // `isExternalStorefront` exists from Shopware 6.7.14 on, so it is read without its getter.
        $isExternalStorefront = true === ($domain->getVars()['isExternalStorefront'] ?? null);
        $salesChannel = $domain->getSalesChannel();

        return ($isExternalStorefront ? 4 : 0)
            + ($domain->getLanguageId() === ($languageId ?? $salesChannel?->getLanguageId()) ? 2 : 0)
            + ($domain->getCurrencyId() === ($currencyId ?? $salesChannel?->getCurrencyId()) ? 1 : 0);
    }

    /**
     * @param list<string> $requestUrls
     * @param list<string> $hostVariants
     */
    private function resolveFromNormalizedRequestUrls(array $requestUrls, array $hostVariants, ?Context $context): ?SalesChannelResolution
    {
        if ([] === $hostVariants) {
            return null;
        }

        $candidates = $this->loadDomainCandidates($hostVariants, $context ?? Context::createDefaultContext());

        foreach ($candidates as $candidate) {
            foreach (self::normalizedUrlVariants($candidate['url']) as $domainUrl) {
                if (\in_array($domainUrl, $requestUrls, true)) {
                    return $this->resolutionFromCandidate($candidate);
                }
            }
        }

        $bestMatch = null;
        $bestLength = -1;

        foreach ($candidates as $candidate) {
            foreach (self::normalizedUrlVariants($candidate['url']) as $domainUrl) {
                foreach ($requestUrls as $requestUrl) {
                    if (!str_starts_with($requestUrl, $domainUrl) || \strlen($domainUrl) <= $bestLength) {
                        continue;
                    }

                    $bestMatch = $this->resolutionFromCandidate($candidate);
                    $bestLength = \strlen($domainUrl);
                }
            }
        }

        return $bestMatch;
    }

    /**
     * The longest profile domain the request URL starts with, failing closed when more than one
     * sales channel configures it.
     *
     * @param list<string> $requestUrls
     */
    private function resolveByProfileDomain(array $requestUrls): ?SalesChannelResolution
    {
        $matches = [];
        $bestLength = -1;

        foreach ($this->profileDomains() as $salesChannelId => $profileDomain) {
            foreach (self::normalizedUrlVariants($profileDomain) as $profileDomainUrl) {
                foreach ($requestUrls as $requestUrl) {
                    $length = \strlen($profileDomainUrl);
                    if (!str_starts_with($requestUrl, $profileDomainUrl) || $length < $bestLength) {
                        continue;
                    }

                    if ($length > $bestLength) {
                        $matches = [];
                        $bestLength = $length;
                    }

                    $matches[$salesChannelId] = $profileDomain;
                }
            }
        }

        if (1 !== \count($matches)) {
            return null;
        }

        $salesChannelId = (string) array_key_first($matches);

        return new SalesChannelResolution($salesChannelId, rtrim($matches[$salesChannelId], '/'));
    }

    /**
     * @return array<string, string> profile domain by sales channel id
     */
    private function profileDomains(): array
    {
        $configRepository = $this->configRepository;
        if (null === $configRepository) {
            return [];
        }

        if (null === $this->cache) {
            return $configRepository->profileDomains();
        }

        return $this->cache->get(self::PROFILE_DOMAINS_CACHE_KEY, static function (ItemInterface $item) use ($configRepository): array {
            $item->tag(self::CACHE_TAG);

            return $configRepository->profileDomains();
        });
    }

    /**
     * @param list<string> $hostVariants
     *
     * @return list<DomainCandidate>
     */
    private function loadDomainCandidates(array $hostVariants, Context $context): array
    {
        $hostVariants = array_values(array_unique($hostVariants));
        if ([] === $hostVariants) {
            return [];
        }

        if (null === $this->cache) {
            return $this->searchDomainCandidates($hostVariants, $context);
        }

        $cacheKey = self::CACHE_KEY_PREFIX.rtrim(strtr(base64_encode(implode('|', $hostVariants)), '+/', '-_'), '=');

        return $this->cache->get($cacheKey, function (ItemInterface $item) use ($hostVariants, $context): array {
            $item->tag(self::CACHE_TAG);

            return $this->searchDomainCandidates($hostVariants, $context);
        });
    }

    /**
     * @param list<string> $hostVariants
     *
     * @return list<DomainCandidate>
     */
    private function searchDomainCandidates(array $hostVariants, Context $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new MultiFilter(
            MultiFilter::CONNECTION_OR,
            array_map(
                static fn (string $host): ContainsFilter => new ContainsFilter('url', '://'.$host),
                $hostVariants,
            ),
        ));

        $domains = $this->domainRepository->search($criteria, $context)->getEntities()->getElements();
        $candidates = [];

        foreach ($domains as $domain) {
            $candidate = $this->candidateFromDomain($domain);
            if (null !== $candidate) {
                $candidates[] = $candidate;
            }
        }

        return $candidates;
    }

    /**
     * @return DomainCandidate|null
     */
    private function candidateFromDomain(SalesChannelDomainEntity $domain): ?array
    {
        $id = $domain->getId();
        $salesChannelId = $domain->getSalesChannelId();
        $url = $domain->getUrl();

        if ('' === $url) {
            return null;
        }

        return [
            'id' => $id,
            'salesChannelId' => $salesChannelId,
            'url' => $url,
            'languageId' => $domain->getLanguageId(),
            'currencyId' => $domain->getCurrencyId(),
        ];
    }

    /**
     * @param DomainCandidate $candidate
     */
    private function resolutionFromCandidate(array $candidate): SalesChannelResolution
    {
        return new SalesChannelResolution(
            $candidate['salesChannelId'],
            rtrim($candidate['url'], '/'),
            $candidate['id'],
            $candidate['languageId'],
            $candidate['currencyId'],
        );
    }

    /**
     * @return list<string>
     */
    private static function normalizedUrls(string $scheme, string $host, ?int $port, string $path): array
    {
        $scheme = strtolower($scheme);
        $path = self::normalizePath($path);
        $portPart = self::normalizePort($scheme, $port);
        $urls = [];

        foreach (self::hostVariants($host) as $hostVariant) {
            $urls[] = rtrim($scheme.'://'.$hostVariant.$portPart.$path, '/').'/';
        }

        return array_values(array_unique($urls));
    }

    /**
     * @return list<string>
     */
    private function hostVariantsFromUri(string $absoluteUri): array
    {
        $host = parse_url($absoluteUri, \PHP_URL_HOST);
        if (!\is_string($host) || '' === $host) {
            return [];
        }

        return self::hostVariants($host);
    }

    /**
     * @return list<string>
     */
    private static function hostVariants(string $host): array
    {
        $host = strtolower(trim($host));
        $variants = [$host];

        if (!str_contains($host, ':')) {
            $unicodeHost = idn_to_utf8($host);
            if (\is_string($unicodeHost) && '' !== $unicodeHost) {
                $variants[] = strtolower($unicodeHost);
            }

            $asciiHost = idn_to_ascii($host);
            if (\is_string($asciiHost) && '' !== $asciiHost) {
                $variants[] = strtolower($asciiHost);
            }
        }

        return array_values(array_unique($variants));
    }

    private static function normalizePath(string $path): string
    {
        if ('' === $path || '/' === $path) {
            return '/';
        }

        return '/'.ltrim($path, '/');
    }

    private static function normalizePort(string $scheme, ?int $port): string
    {
        if (null === $port || ('http' === $scheme && 80 === $port) || ('https' === $scheme && 443 === $port)) {
            return '';
        }

        return ':'.$port;
    }
}
