import templateMt from './swag-agentic-commerce-index.mt.html.twig';
import templateSw from './swag-agentic-commerce-index.sw.html.twig';
import '../swag-agentic-commerce.scss';
import heroIllustration from '../../asset/hero-illustration.svg.js';
import { useMtComponents } from '../../../../extension/sw-sales-channel/agentic-commerce/admin-version';

const HERO_ILLUSTRATION_SRC = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(heroIllustration)}`;

Shopware.Component.register('swag-agentic-commerce-index', {
    template: useMtComponents() ? templateMt : templateSw,

    inject: ['ucpAdminApiService'],

    data() {
        return {
            isLoading: true,
            loadError: false,
            overview: null,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        heroIllustrationSrc() {
            return HERO_ILLUSTRATION_SRC;
        },

        status() {
            return this.overview?.status ?? null;
        },

        candidateCount() {
            return this.overview?.candidates?.length ?? 0;
        },

        needsAttention() {
            return this.overview?.needsAttention ?? [];
        },

        blockedCount() {
            return this.needsAttention
                .filter((channel) => (channel.findings ?? []).some((finding) => finding.severity === 'error'))
                .length;
        },

        warningCount() {
            return this.needsAttention.length - this.blockedCount;
        },

        statusText() {
            if (this.status === 'setup_needed') {
                return this.$tc('swag-agentic-commerce.overview.statusSetupNeeded', this.candidateCount, { count: this.candidateCount });
            }

            if (this.status !== 'ready') {
                return this.$t('swag-agentic-commerce.overview.statusNoStorefront');
            }

            if (this.blockedCount > 0) {
                return this.$tc('swag-agentic-commerce.overview.statusBlocked', this.blockedCount, { count: this.blockedCount });
            }

            if (this.warningCount > 0) {
                return this.$tc('swag-agentic-commerce.overview.statusReadyWithWarnings', this.warningCount, { count: this.warningCount });
            }

            return this.$t('swag-agentic-commerce.overview.statusReady');
        },

        statusModifier() {
            if (this.status === 'ready') {
                return this.blockedCount > 0 ? 'attention' : 'success';
            }

            return this.status === 'setup_needed' ? 'attention' : 'neutral';
        },
    },

    created() {
        this.loadOverview();
    },

    methods: {
        loadOverview() {
            this.isLoading = true;
            this.loadError = false;

            return this.ucpAdminApiService.getSetupOverview()
                .then((response) => {
                    this.overview = response.data.data;
                })
                .catch(() => {
                    this.loadError = true;
                })
                .finally(() => {
                    this.isLoading = false;
                });
        },

        openPrepare() {
            this.$router.push({ name: 'swag.agentic.commerce.prepare' });
        },

        openSalesChannel(salesChannelId) {
            this.$router.push({ name: 'sw.sales.channel.detail.agenticCommerce', params: { id: salesChannelId } });
        },
    },
});
