<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Profile;

use Swag\AgenticCommerce\Ucp\Capability\UcpCapabilityCatalog;
use Swag\AgenticCommerce\Ucp\Capability\UcpExtensionAvailability;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\Mcp\StoreApiMcpAvailability;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Ucp\Sdk\Contract\ProfileContributorInterface;
use Ucp\Sdk\Enum\Transport;
use Ucp\Sdk\Model\Profile\CapabilityDescriptor;
use Ucp\Sdk\Model\Profile\PlatformProfile;
use Ucp\Sdk\Model\Profile\ProfileBuildInput;
use Ucp\Sdk\Model\Profile\ServiceEndpoint;

/** @internal */
final class CapabilityFilteringProfileContributor implements ProfileContributorInterface
{
    public function __construct(
        private readonly SalesChannelDomainResolver $domainResolver,
        private readonly UcpConfigService $configService,
        private readonly StoreApiMcpAvailability $mcpAvailability,
        private readonly UcpExtensionAvailability $extensionAvailability,
        private readonly ProfileDraftConfig $draftConfig,
    ) {
    }

    public function contribute(PlatformProfile $profile, ProfileBuildInput $input): PlatformProfile
    {
        $salesChannelId = $input->tenantIdentifier ?? $this->domainResolver->resolveByBaseUri($input->baseUri)?->salesChannelId;
        $config = $this->draftConfig->current() ?? $this->configService->getConfig($salesChannelId);
        $enabledDescriptors = $config->runtimeEnabledCapabilityDescriptors();
        if (!$this->extensionAvailability->supportsIdentityLinking()) {
            $enabledDescriptors = array_values(array_diff($enabledDescriptors, [UcpCapabilityCatalog::DESCRIPTOR_IDENTITY_LINKING]));
        }

        if (!$this->extensionAvailability->supportsPaymentTokenization()) {
            $enabledDescriptors = array_values(array_diff($enabledDescriptors, [UcpCapabilityCatalog::DESCRIPTOR_PAYMENT_TOKENIZATION]));
        }

        $enabledTransports = array_map(
            static fn (Transport $transport): string => $transport->value,
            $config->runtimeTransports($this->mcpAvailability->isAvailable($salesChannelId)),
        );

        $capabilities = array_intersect_key($profile->capabilities, array_flip($enabledDescriptors));

        // No UCP release defines `dev.ucp.shopping.payment_tokenization`: tokenization is a payment
        // handler concern, so the id is never published.
        unset($capabilities[UcpCapabilityCatalog::DESCRIPTOR_PAYMENT_TOKENIZATION]);
        $capabilities = $this->withAdditionalDescriptors($capabilities, $enabledDescriptors);
        $capabilities = $this->withPrunedDiscountExtension($capabilities);
        $services = $profile->services;

        if (!$config->active) {
            $services = [];
        } else {
            $services = [
                'dev.ucp.shopping' => array_values(array_filter(
                    $profile->services['dev.ucp.shopping'] ?? [],
                    static fn (ServiceEndpoint $endpoint): bool => \in_array($endpoint->transport->value, $enabledTransports, true),
                )),
            ];
        }

        return new PlatformProfile(
            version: $profile->version,
            services: $services,
            capabilities: $capabilities,
            paymentHandlers: $config->active ? $profile->paymentHandlers : [],
            signingKeys: $profile->signingKeys,
            supportedVersions: $profile->supportedVersions,
        );
    }

    /**
     * @param array<string, list<CapabilityDescriptor>> $capabilities
     *
     * @return array<string, list<CapabilityDescriptor>>
     */
    private function withPrunedDiscountExtension(array $capabilities): array
    {
        if (!isset($capabilities[UcpCapabilityCatalog::DESCRIPTOR_DISCOUNT])) {
            return $capabilities;
        }

        $extends = array_values(array_intersect([
            UcpCapabilityCatalog::DESCRIPTOR_CART,
            UcpCapabilityCatalog::DESCRIPTOR_CHECKOUT,
        ], array_keys($capabilities)));

        if ([] === $extends) {
            unset($capabilities[UcpCapabilityCatalog::DESCRIPTOR_DISCOUNT]);

            return $capabilities;
        }

        $capabilities[UcpCapabilityCatalog::DESCRIPTOR_DISCOUNT] = array_map(
            static fn (CapabilityDescriptor $descriptor): CapabilityDescriptor => new CapabilityDescriptor(
                name: $descriptor->name,
                version: $descriptor->version,
                specUrl: $descriptor->specUrl,
                schemaUrl: $descriptor->schemaUrl,
                extends: $extends,
                config: $descriptor->config,
            ),
            $capabilities[UcpCapabilityCatalog::DESCRIPTOR_DISCOUNT],
        );

        return $capabilities;
    }

    /**
     * Publish the descriptors a single capability class cannot report.
     *
     * `CapabilityInterface::describe()` returns one descriptor, so the SDK builds one entry
     * per registered capability -- but the catalog capability implements two of the
     * specification's capabilities, search and lookup, and a business that advertises only
     * one of them cannot negotiate the other. The filter above can only remove, so the
     * second name is added here, from the same catalog the descriptors themselves come from.
     *
     * @param array<string, list<CapabilityDescriptor>> $capabilities
     * @param list<string>                              $enabledDescriptors
     *
     * @return array<string, list<CapabilityDescriptor>>
     */
    private function withAdditionalDescriptors(array $capabilities, array $enabledDescriptors): array
    {
        foreach (UcpCapabilityCatalog::allConfigKeys() as $configKey) {
            foreach (UcpCapabilityCatalog::descriptors($configKey) as $descriptor) {
                if (isset($capabilities[$descriptor->name])) {
                    continue;
                }

                if (!\in_array($descriptor->name, $enabledDescriptors, true)) {
                    continue;
                }

                // Only alongside a sibling the SDK did build. Without that check this would
                // advertise a capability whose class is not registered at all, which is the
                // mistake it exists to correct rather than repeat.
                if (!$this->hasSiblingDescriptor($capabilities, $configKey)) {
                    continue;
                }

                $capabilities[$descriptor->name] = [$descriptor];
            }
        }

        return $capabilities;
    }

    /**
     * @param array<string, list<CapabilityDescriptor>> $capabilities
     */
    private function hasSiblingDescriptor(array $capabilities, string $configKey): bool
    {
        foreach (UcpCapabilityCatalog::descriptorNamesForConfigKey($configKey) as $name) {
            if (isset($capabilities[$name])) {
                return true;
            }
        }

        return false;
    }
}
