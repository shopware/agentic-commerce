/**
 * @sw-package discovery
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    KNOWN_FINDING_CODES,
    chunk,
    filterCandidates,
    findingFix,
    findingSnippetKey,
    groupResults,
    mergeResults,
    selectedIds,
} from './setup-state';

const candidates = [
    { salesChannelId: 'a', name: 'Storefront A' },
    { salesChannelId: 'b', name: 'Outlet' },
    { salesChannelId: 'c', name: 'Storefront C' },
];

const readSnippets = (locale) => JSON.parse(readFileSync(resolve(__dirname, `snippet/${locale}.json`), 'utf8'));

describe('swag-agentic-commerce setup state', () => {
    it('sends the selection in chunks the admin client can finish in time', () => {
        const ids = Array.from({ length: 23 }, (_, index) => `id-${index}`);

        expect(chunk(ids).map((part) => part.length)).toEqual([10, 10, 3]);
        expect(chunk([])).toEqual([]);
    });

    it('keeps the selected ids in list order and skips deselected ones', () => {
        expect(selectedIds(candidates, { c: true, a: true, b: false })).toEqual(['a', 'c']);
    });

    it('filters the selection list by name, ignoring case and surrounding spaces', () => {
        expect(filterCandidates(candidates, '  storefront ').map((candidate) => candidate.salesChannelId)).toEqual(['a', 'c']);
        expect(filterCandidates(candidates, '')).toBe(candidates);
    });

    it('shows the success screen only when every channel was prepared without a problem', () => {
        const clean = groupResults([
            { salesChannelId: 'a', status: 'prepared', findings: [{ severity: 'info', code: 'existing_settings_kept' }] },
            { salesChannelId: 'b', status: 'already_active', findings: [] },
        ]);
        const mixed = groupResults([
            { salesChannelId: 'a', status: 'prepared', findings: [{ severity: 'warning', code: 'path_prefixed_domain' }] },
            { salesChannelId: 'b', status: 'failed', findings: [{ severity: 'error', code: 'prepare_failed' }] },
            { salesChannelId: 'c', status: 'prepared', findings: [] },
        ]);

        expect(clean.allClean).toBe(true);
        expect(mixed.allClean).toBe(false);
        expect(mixed.failed.map((result) => result.salesChannelId)).toEqual(['b']);
        expect(mixed.withWarnings.map((result) => result.salesChannelId)).toEqual(['a']);
        expect(mixed.successful.map((result) => result.salesChannelId)).toEqual(['c']);
        expect(groupResults([]).allClean).toBe(false);
    });

    it('lets a retry replace the earlier result of the same channel', () => {
        const merged = mergeResults(
            [{ salesChannelId: 'a', status: 'failed' }, { salesChannelId: 'b', status: 'prepared' }],
            [{ salesChannelId: 'a', status: 'already_active' }],
        );

        expect(merged).toEqual([{ salesChannelId: 'a', status: 'already_active' }, { salesChannelId: 'b', status: 'prepared' }]);
    });

    it('translates known codes and falls back for codes it does not know', () => {
        expect(findingSnippetKey('no_storefront_domain')).toBe('swag-agentic-commerce.findings.no_storefront_domain');
        expect(findingSnippetKey('something_new')).toBe('swag-agentic-commerce.findings.unknown');
    });

    it.each(['en', 'de'])('has a %s text for every finding code', (locale) => {
        const findings = readSnippets(locale)['swag-agentic-commerce'].findings;

        [...KNOWN_FINDING_CODES, 'unknown'].forEach((code) => {
            expect(findings[code]?.trim()).toBeTruthy();
        });
    });

    it('fills the sales channel into the fix command', () => {
        expect(findingFix('idempotency_not_required', 'sc-1')).toEqual({
            snippetKey: 'swag-agentic-commerce.fixes.idempotency_not_required',
            command: 'bin/console ucp:config:set --sales-channel=sc-1 --idempotency=true',
        });
    });

    it.each(['signing_keys_expiring', 'signing_keys_rotation_due'])('rotates a %s key under a new key id instead of replacing the old one', (code) => {
        expect(findingFix(code, 'sc-1').command).toBe(
            'bin/console ucp:signing-keys:generate --sales-channel=sc-1 --kid=<new-key-id>',
        );
    });

    it('has no command for fixes made in the Administration, and no fix for unknown codes', () => {
        expect(findingFix('path_prefixed_domain', 'sc-1')).toEqual({
            snippetKey: 'swag-agentic-commerce.fixes.path_prefixed_domain',
            command: null,
        });
        expect(findingFix('something_new', 'sc-1')).toBeNull();
    });

    it.each(['en', 'de'])('has a %s fix text for every finding that offers a fix', (locale) => {
        const fixes = readSnippets(locale)['swag-agentic-commerce'].fixes;
        const codes = KNOWN_FINDING_CODES.filter((code) => findingFix(code, 'sc-1') !== null);

        expect(codes.length).toBeGreaterThan(0);
        codes.forEach((code) => {
            expect(fixes[code]?.trim()).toBeTruthy();
        });
    });
});
