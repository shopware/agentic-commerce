<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Parameter\AdditionalBundleParameters;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\Kernel;
use Swag\AgenticCommerce\AgenticFiles\AgenticFilesCoreBridgeInterface;
use Swag\AgenticCommerce\AgenticFiles\CoreSalesChannelFileBridge;
use Swag\AgenticCommerce\AgenticFiles\CoreSalesChannelFileFeature;
use Swag\AgenticCommerce\AgenticFiles\Fallback\AgenticFilesFallbackBundle;
use Swag\AgenticCommerce\DependencyInjection\AgenticCommerceCoexistenceCompilerPass;
use Swag\AgenticCommerce\DependencyInjection\TestAgentProfileFetcherCompilerPass;
use Swag\AgenticCommerce\Exception\PluginFilesReplacedException;
use Swag\AgenticCommerce\Exception\SdkNotAvailableException;
use Swag\AgenticCommerce\Ucp\DependencyInjection\AdvertiseUcpToolsWithoutToolsetPinningPass;
use Swag\AgenticCommerce\Ucp\DependencyInjection\ReplaceSdkSigningKeyCommandsPass;
use Swag\AgenticCommerce\Ucp\DependencyInjection\ReplaceSdkUrlSafetyValidatorPass;
use Swag\AgenticCommerce\UpdateProtection\ClassPreloader;
use Swag\AgenticCommerce\UpdateProtection\LeftoverComposerDependencyRemover;
use Swag\AgenticCommerce\UpdateProtection\PendingSdkSchema;
use Swag\AgenticCommerce\UpdateProtection\UpdateProtectionServices;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Ucp\Sdk\Symfony\Bridge\DoctrineDbal\SchemaBootstrapper;

// By path, because this class is used before the plugin's PSR-4 entries are guaranteed.
require_once __DIR__.'/BundledClassLoading.php';

/** @internal */
#[Package('framework')]
final class SwagAgenticCommerce extends Plugin
{
    /**
     * Mirror of Shopware\Core\Defaults::SALES_CHANNEL_TYPE_AGENTIC_COMMERCE in 6.7.10+.
     * Stable UUID shared across all versions so sales channels survive plugin/core transitions.
     */
    public const SALES_CHANNEL_TYPE_AGENTIC_COMMERCE = '5e29f9890c4d4d519a1c7f9d5c24b7c1';

    public const OPEN_AI_PRODUCT_EXPORT_CONFIG_DOMAIN = 'SwagAgenticCommerce.openAiProductExport';

    public const GOOGLE_PRODUCT_EXPORT_CONFIG_DOMAIN = 'SwagAgenticCommerce.googleProductExport';

    public const META_PRODUCT_EXPORT_CONFIG_DOMAIN = 'SwagAgenticCommerce.metaProductExport';

    /** Mirror of ProductExportEntity::FILE_FORMAT_JSONL in 6.7.10+. */
    public const FILE_FORMAT_JSONL = 'jsonl';

    /** Shopware resolves this through the project autoloader; a missing SDK is a failed install. */
    private const SDK_BUNDLE_CLASS = 'Ucp\\Sdk\\Symfony\\UcpSdkBundle';

    private bool $hasRememberedVersionAtBoot = false;

    private ?string $versionAtBoot = null;

    public function getPath(): string
    {
        BundledClassLoading::register();
        $this->rememberVersionAtBoot();

        return parent::getPath();
    }

    public function build(ContainerBuilder $container): void
    {
        BundledClassLoading::register();

        UpdateProtectionServices::register($container);

        $logsDirParameter = $container->hasParameter('kernel.logs_dir') ? $container->getParameter('kernel.logs_dir') : null;
        $logsDir = \is_string($logsDirParameter) ? $logsDirParameter : null;

        $projectDir = $container->hasParameter('kernel.project_dir') ? $container->getParameter('kernel.project_dir') : null;

        if (\is_string($projectDir) && LeftoverComposerDependencyRemover::isLeftoverIn($projectDir, $this->getBasePath())) {
            SdkAvailability::logLeftoverComposerDependency($logsDir);
        }

        // parent::build() loads services.php, which registers nothing while the SDK is missing.
        // This is the one place with a container to read the log directory from, and it runs when
        // the degraded container is compiled rather than on every request.
        if (!SdkAvailability::isUsable($this->getBasePath())) {
            SdkAvailability::logUnusable($this->getBasePath(), $logsDir);

            parent::build($container);

            return;
        }

        parent::build($container);

        $container->addCompilerPass(
            new AgenticCommerceCoexistenceCompilerPass(),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            1000,
        );

        // Runs before the console command-loader pass so the SDK's generic
        // signing-key commands are gone by the time command names are mapped,
        // leaving the plugin's sales-channel-aware subclasses in their place.
        $container->addCompilerPass(
            new ReplaceSdkSigningKeyCommandsPass(),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            10000,
        );

        // Build the SDK's URL-safety validator from the plugin's per-channel/global
        // allowlists instead of the SDK bundle's static (empty) semantic config, so
        // configured remote profile hosts are actually fetchable.
        $container->addCompilerPass(new ReplaceSdkUrlSafetyValidatorPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 1000);

        // Must run after core's McpToolDiscoveryCompilerPass (priority 0 on 6.7.14, 20 from 6.7.15), which resets the list.
        $container->addCompilerPass(new AdvertiseUcpToolsWithoutToolsetPinningPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -10);

        // In the test environment, swap the SDK's HTTP agent-profile fetcher for a fixed,
        // test-supplied one so the functional suite can negotiate the UCP handshake offline.
        $container->addCompilerPass(
            new TestAgentProfileFetcherCompilerPass(),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            1000,
        );

        if (\is_string($projectDir)) {
            $this->bootstrapPendingSdkSchema($projectDir);
        }
    }

    /**
     * @return list<Bundle>
     */
    public function getAdditionalBundles(AdditionalBundleParameters $parameters): array
    {
        BundledClassLoading::register();

        // Both bundles below need services this plugin only registers with a usable SDK, so a
        // plugin whose SDK is missing or at another version contributes nothing rather than
        // taking the shop down with it.
        if (!SdkAvailability::isUsable($this->getBasePath())) {
            return [];
        }

        $bundleClass = self::SDK_BUNDLE_CLASS;

        /** @var list<Bundle> $bundles */
        $bundles = [new $bundleClass()];

        if (!CoreSalesChannelFileFeature::isAvailableByClass()) {
            $bundles[] = new AgenticFilesFallbackBundle();
        }

        return $bundles;
    }

    public function install(InstallContext $installContext): void
    {
        BundledClassLoading::register();
        $this->assertFilesAreTheBootedVersion();

        parent::install($installContext);

        $this->bootstrapSdkSchema();
        $this->syncCoreAgenticFiles();
    }

    public function update(UpdateContext $updateContext): void
    {
        BundledClassLoading::register();
        $this->assertFilesAreTheBootedVersion();

        parent::update($updateContext);

        $this->removeLeftoverComposerDependency($updateContext);
        $this->markSdkSchemaAsPending();
        $this->bootstrapSdkSchema();
        $this->syncCoreAgenticFiles();
    }

    public function postUpdate(UpdateContext $updateContext): void
    {
        BundledClassLoading::register();
        $this->assertFilesAreTheBootedVersion();

        parent::postUpdate($updateContext);
    }

    public function activate(ActivateContext $activateContext): void
    {
        BundledClassLoading::register();
        $this->assertFilesAreTheBootedVersion();

        parent::activate($activateContext);

        $this->bootstrapSdkSchema();
        $this->syncCoreAgenticFiles();
    }

    /**
     * False for the release archive, which bundles the SDK, and for a copy in `vendor/`, which the project's
     * composer.json manages; otherwise core would run `composer remove` on uninstall. A development checkout
     * requires the SDK through Composer.
     */
    public function executeComposerCommands(): bool
    {
        $basePath = $this->getBasePath();

        if (is_dir($basePath.'/'.BundledClassLoading::BUNDLED_SDK_DIRECTORY)) {
            return false;
        }

        $vendorDir = BundledClassLoading::shopVendorDirectory();

        return null === $vendorDir || !BundledClassLoading::isInVendor($basePath, $vendorDir);
    }

    /**
     * @return array<string, list<string>>
     */
    public function enrichPrivileges(): array
    {
        return [
            'ucp.viewer' => ['system_config:read', 'sales_channel:read', 'sales_channel_domain:read'],
            'ucp.editor' => ['ucp.viewer', 'system_config:update'],
            'ucp.key_rotator' => ['ucp.viewer'],
        ];
    }

    private static function readVersion(string $pluginRoot): ?string
    {
        $manifestVersion = BundledClassLoading::readManifest($pluginRoot)['version'] ?? null;

        return \is_string($manifestVersion) ? $manifestVersion : null;
    }

    private function rememberVersionAtBoot(): void
    {
        // Core's AssetBundleRegistrationCompilerPass calls getPath() on an instance built without the constructor.
        if ($this->hasRememberedVersionAtBoot || !(new \ReflectionProperty(Plugin::class, 'basePath'))->isInitialized($this)) {
            return;
        }

        $this->hasRememberedVersionAtBoot = true;
        $this->versionAtBoot = self::readVersion($this->getBasePath());
    }

    /**
     * PHP cannot unload a class, so old code must not run against replaced files unless the preload loaded them all.
     */
    private function assertFilesAreTheBootedVersion(): void
    {
        if (null === $this->versionAtBoot || ClassPreloader::hasLoadedEveryClass()) {
            return;
        }

        $versionOnDisk = self::readVersion($this->getBasePath());

        if ($versionOnDisk !== $this->versionAtBoot) {
            throw PluginFilesReplacedException::whileTheProcessWasRunning($this->versionAtBoot, $versionOnDisk);
        }
    }

    private function removeLeftoverComposerDependency(UpdateContext $updateContext): void
    {
        if (isset($this->container)) {
            LeftoverComposerDependencyRemover::withComposer($this->container, $this->getBasePath())
                ->removeWhenCoreDoesNot($updateContext->getCurrentShopwareVersion());
        }
    }

    private function syncCoreAgenticFiles(): void
    {
        // install() runs before the plugin's services exist; from activate() on the container
        // has them, and only then can a decorated type resolver be honoured.
        if (isset($this->container) && $this->container->has(AgenticFilesCoreBridgeInterface::class)) {
            $bridge = $this->container->get(AgenticFilesCoreBridgeInterface::class);
            if ($bridge instanceof AgenticFilesCoreBridgeInterface) {
                $bridge->syncActiveUcpSalesChannels();

                return;
            }
        }

        CoreSalesChannelFileBridge::syncActiveUcpSalesChannelsWithConnection(Kernel::getConnection());
    }

    private function bootstrapSdkSchema(): void
    {
        if (!SdkAvailability::isUsable($this->getBasePath())) {
            return;
        }

        if (!class_exists(SchemaBootstrapper::class)) {
            throw SdkNotAvailableException::bundleCouldNotBeLoaded();
        }

        // The plugin is not active during install yet, so SDK services are not wired into the container.
        // Build the bootstrapper directly and keep request handling free from schema checks.
        (new SchemaBootstrapper(Kernel::getConnection()))->ensureSchema();
    }

    private function markSdkSchemaAsPending(): void
    {
        $projectDir = isset($this->container) && $this->container->hasParameter('kernel.project_dir')
            ? $this->container->getParameter('kernel.project_dir')
            : null;

        if (\is_string($projectDir)) {
            PendingSdkSchema::markIn($projectDir);
        }
    }

    /**
     * Runs only with the marker, because the SDK's schema diff drops columns it does not know.
     *
     * Compiling the container must never fail over the schema, and a `cache:clear` in a deployment step
     * often has no database to reach.
     */
    private function bootstrapPendingSdkSchema(string $projectDir): void
    {
        PendingSdkSchema::applyWhenMarkedIn($projectDir, function (): bool {
            try {
                Kernel::getConnection()->executeQuery('SELECT 1');
            } catch (\Throwable) {
                return false;
            }

            $this->bootstrapSdkSchema();

            return true;
        });
    }
}
