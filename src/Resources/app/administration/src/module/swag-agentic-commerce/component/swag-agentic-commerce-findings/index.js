import template from './swag-agentic-commerce-findings.html.twig';
import { findingFix, findingSnippetKey } from '../../setup-state';

Shopware.Component.register('swag-agentic-commerce-findings', {
    template,

    props: {
        findings: {
            type: Array,
            required: true,
        },

        salesChannelId: {
            type: String,
            required: false,
            default: null,
        },
    },

    computed: {
        items() {
            return this.findings.map((finding, index) => {
                const params = { file: finding.file ?? '' };
                const fix = this.salesChannelId === null ? null : findingFix(finding.code, this.salesChannelId);

                return {
                    key: `${finding.code}-${finding.file ?? index}`,
                    severity: finding.severity,
                    text: this.$t(findingSnippetKey(finding.code), params),
                    fix: fix === null ? null : this.$t(fix.snippetKey, params),
                    command: fix?.command ?? null,
                };
            });
        },
    },
});
