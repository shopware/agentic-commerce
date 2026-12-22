import { currentAdminVersion, isVersionAtLeast } from '../../extension/sw-sales-channel/agentic-commerce/admin-version';

/**
 * The settings group of the Agentic Commerce tile, evaluated once at registration because 6.5
 * only accepts a string. 6.6 renders the `commerce` group only with the 6.7 feature flag on.
 *
 * @param {string} [version]
 * @param {{ isActive?: (flag: string) => boolean }} [feature]
 * @returns {'commerce' | 'shop'}
 */
export function resolveSettingsGroup(version = currentAdminVersion(), feature = Shopware?.Feature) {
    if (isVersionAtLeast(version, 6, 7)) {
        return 'commerce';
    }

    if (isVersionAtLeast(version, 6, 6) && feature?.isActive?.('v6.7.0.0') === true) {
        return 'commerce';
    }

    return 'shop';
}
