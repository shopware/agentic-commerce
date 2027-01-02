<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Admin\SigningKey;

use Doctrine\DBAL\Exception\ConnectionException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Symfony\Component\HttpKernel\CacheWarmer\CacheWarmerInterface;

/**
 * Gives every active UCP sales channel a signing key again after the update from UCP SDK 0.0.x, whose keys v1
 * cannot decrypt.
 *
 * The plugin's update() calls it when the running container already is the new version's. Otherwise the next
 * container build does, as a cache warmer, after SwagAgenticCommerce::build() has created the tables.
 *
 * @internal
 */
#[Package('framework')]
final class SigningKeyProvisioner implements CacheWarmerInterface
{
    /**
     * @param \Closure(): UcpConfigService $configService a closure, so that a build without a database does not fail on creating it
     */
    public function __construct(
        private readonly \Closure $configService,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function provision(): void
    {
        try {
            ($this->configService)()->ensureSigningKeys();
        } catch (ConnectionException) {
            // A container build in a deployment pipeline often has no database to reach.
        } catch (\Throwable $exception) {
            $this->logger->error('The signing keys of the active UCP sales channels could not be checked. Run "bin/console ucp:config:validate" to find sales channels without one.', ['exception' => $exception]);
        }
    }

    public function isOptional(): bool
    {
        // The kernel runs only the non-optional warmers when it builds the container on a request.
        return false;
    }

    /**
     * @return list<string>
     */
    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        $this->provision();

        return [];
    }
}
