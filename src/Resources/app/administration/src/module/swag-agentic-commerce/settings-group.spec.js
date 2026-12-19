/**
 * @sw-package discovery
 */
import { resolveSettingsGroup } from './settings-group';

const featureFlag = (active) => ({ isActive: (flag) => flag === 'v6.7.0.0' && active });

describe('swag-agentic-commerce settings group', () => {
    it.each([
        ['6.5.8.19', featureFlag(false), 'shop'],
        ['6.6.10.0', featureFlag(false), 'shop'],
        ['6.6.10.0', featureFlag(true), 'commerce'],
        ['6.7.4.0', featureFlag(false), 'commerce'],
        ['6.7.9999999.9999999', undefined, 'commerce'],
        ['', undefined, 'shop'],
    ])('on %s puts the tile into the group that settings page renders', (version, feature, group) => {
        expect(resolveSettingsGroup(version, feature)).toBe(group);
    });
});
