/**
 * Pure helpers of the "Make your Sales Channels AI-ready" wizard.
 */

/** Ids per request; the trunk admin HTTP client gives up after 30 seconds. */
export const PREPARE_CHUNK_SIZE = 10;

export const RESULT_PREPARED = 'prepared';
export const RESULT_ALREADY_ACTIVE = 'already_active';
export const RESULT_FAILED = 'failed';

const SNIPPET_PREFIX = 'swag-agentic-commerce.findings.';

/** Codes the backend reports; anything else falls back to a generic text. */
export const KNOWN_FINDING_CODES = [
    'existing_settings_kept',
    'sales_channel_inactive',
    'maintenance_mode',
    'no_storefront_domain',
    'path_prefixed_domain',
    'profile_domain_unmatched',
    'no_active_signing_key',
    'signing_keys_expiring',
    'signing_keys_rotation_due',
    'signature_policy_log',
    'signature_policy_off',
    'idempotency_not_required',
    'no_capabilities',
    'no_transports',
    'embedded_allowed_origins_missing',
    'embedded_frame_ancestors_missing',
    'ai_file_disabled',
    'ai_file_missing',
    'config_unreadable',
    'not_found',
    'not_eligible',
    'prepare_failed',
];

/**
 * @template T
 * @param {T[]} items
 * @param {number} [size]
 * @returns {T[][]}
 */
export function chunk(items, size = PREPARE_CHUNK_SIZE) {
    const chunks = [];
    for (let index = 0; index < items.length; index += size) {
        chunks.push(items.slice(index, index + size));
    }

    return chunks;
}

/**
 * @param {{ salesChannelId: string }[]} candidates
 * @param {Record<string, boolean>} selection
 * @returns {string[]} the selected ids in list order
 */
export function selectedIds(candidates, selection) {
    return candidates
        .map((candidate) => candidate.salesChannelId)
        .filter((id) => selection[id] === true);
}

/**
 * @param {{ name: string }[]} candidates
 * @param {string} term
 */
export function filterCandidates(candidates, term) {
    const needle = (term ?? '').trim().toLowerCase();
    if (needle === '') {
        return candidates;
    }

    return candidates.filter((candidate) => (candidate.name ?? '').toLowerCase().includes(needle));
}

/**
 * @param {{ severity: string }[]} findings
 */
export function hasProblems(findings) {
    return (findings ?? []).some((finding) => finding.severity !== 'info');
}

/**
 * @param {{ status: string, findings: { severity: string }[] }[]} results
 * @returns {{ successful: object[], withWarnings: object[], failed: object[], allClean: boolean }}
 */
export function groupResults(results) {
    const successful = [];
    const withWarnings = [];
    const failed = [];

    results.forEach((result) => {
        if (result.status === RESULT_FAILED) {
            failed.push(result);
        } else if (hasProblems(result.findings)) {
            withWarnings.push(result);
        } else {
            successful.push(result);
        }
    });

    return { successful, withWarnings, failed, allClean: results.length > 0 && withWarnings.length === 0 && failed.length === 0 };
}

/**
 * Later results replace earlier ones for the same channel, so a retry shows the newest outcome.
 *
 * @param {{ salesChannelId: string }[]} previous
 * @param {{ salesChannelId: string }[]} next
 */
export function mergeResults(previous, next) {
    const byId = new Map(previous.map((result) => [result.salesChannelId, result]));
    next.forEach((result) => byId.set(result.salesChannelId, result));

    return [...byId.values()];
}

const FIX_SNIPPET_PREFIX = 'swag-agentic-commerce.fixes.';

const FINDING_FIX_CODES = [
    'sales_channel_inactive',
    'maintenance_mode',
    'no_storefront_domain',
    'path_prefixed_domain',
    'profile_domain_unmatched',
    'no_active_signing_key',
    'signing_keys_expiring',
    'signing_keys_rotation_due',
    'signature_policy_log',
    'signature_policy_off',
    'idempotency_not_required',
    'no_capabilities',
    'no_transports',
    'embedded_allowed_origins_missing',
    'embedded_frame_ancestors_missing',
    'ai_file_disabled',
    'ai_file_missing',
];

const FINDING_COMMANDS = {
    no_active_signing_key: 'bin/console ucp:signing-keys:generate --sales-channel={salesChannelId}',
    signing_keys_expiring: 'bin/console ucp:signing-keys:generate --sales-channel={salesChannelId} --kid=<new-key-id>',
    signing_keys_rotation_due: 'bin/console ucp:signing-keys:generate --sales-channel={salesChannelId} --kid=<new-key-id>',
    signature_policy_log: 'bin/console ucp:config:set --sales-channel={salesChannelId} --signature-policy=strict',
    signature_policy_off: 'bin/console ucp:config:set --sales-channel={salesChannelId} --signature-policy=strict',
    idempotency_not_required: 'bin/console ucp:config:set --sales-channel={salesChannelId} --idempotency=true',
    embedded_allowed_origins_missing: 'bin/console ucp:config:set --sales-channel={salesChannelId} --embedded-allowed-origins=<origin>',
    embedded_frame_ancestors_missing: 'bin/console ucp:config:set --sales-channel={salesChannelId} --embedded-frame-ancestors=<origin>',
};

/**
 * @param {string} code
 * @param {string} salesChannelId
 * @returns {{ snippetKey: string, command: string|null }|null}
 */
export function findingFix(code, salesChannelId) {
    if (!FINDING_FIX_CODES.includes(code)) {
        return null;
    }

    const command = FINDING_COMMANDS[code] ?? null;

    return {
        snippetKey: `${FIX_SNIPPET_PREFIX}${code}`,
        command: command === null ? null : command.replace('{salesChannelId}', salesChannelId),
    };
}

/**
 * @param {string} code
 * @returns {string}
 */
export function findingSnippetKey(code) {
    return KNOWN_FINDING_CODES.includes(code) ? `${SNIPPET_PREFIX}${code}` : `${SNIPPET_PREFIX}unknown`;
}
