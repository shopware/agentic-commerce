/**
 * @sw-package discovery
 */
const register = jest.fn();

global.Shopware = {
    ...global.Shopware,
    Component: { register },
};

require('./index');

const component = register.mock.calls[0][1];

function items(findings, salesChannelId = null) {
    const vm = {
        findings,
        salesChannelId,
        $t: (key, params) => (params?.file ? `${key}(${params.file})` : key),
    };

    return component.computed.items.call(vm);
}

describe('swag-agentic-commerce-findings', () => {
    it('shows the fix text and command of a finding for a known sales channel', () => {
        expect(items([{ severity: 'warning', code: 'signing_keys_expiring' }], 'sc-1')).toEqual([{
            key: 'signing_keys_expiring-0',
            severity: 'warning',
            text: 'swag-agentic-commerce.findings.signing_keys_expiring',
            fix: 'swag-agentic-commerce.fixes.signing_keys_expiring',
            command: 'bin/console ucp:signing-keys:generate --sales-channel=sc-1 --kid=<new-key-id>',
        }]);
    });

    it('passes the file name to the fix text', () => {
        const [item] = items([{ severity: 'warning', code: 'ai_file_missing', file: 'llms.txt' }], 'sc-1');

        expect(item.fix).toBe('swag-agentic-commerce.fixes.ai_file_missing(llms.txt)');
        expect(item.command).toBeNull();
    });

    it('shows no fix without a sales channel', () => {
        const [item] = items([{ severity: 'warning', code: 'path_prefixed_domain' }]);

        expect(item.fix).toBeNull();
        expect(item.command).toBeNull();
    });
});
