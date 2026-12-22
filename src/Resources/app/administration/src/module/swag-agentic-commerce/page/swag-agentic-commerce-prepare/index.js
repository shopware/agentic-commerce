import templateMt from './swag-agentic-commerce-prepare.mt.html.twig';
import templateSw from './swag-agentic-commerce-prepare.sw.html.twig';
import '../swag-agentic-commerce.scss';
import { useMtComponents } from '../../../../extension/sw-sales-channel/agentic-commerce/admin-version';
import {
    RESULT_FAILED,
    chunk,
    filterCandidates,
    groupResults,
    mergeResults,
    selectedIds,
} from '../../setup-state';

/** Phases of the page; nothing is written before `applying`. */
export const PHASE = {
    LOADING: 'loading',
    LOAD_ERROR: 'load_error',
    NOTHING_TO_DO: 'nothing_to_do',
    REVIEW: 'review',
    APPLYING: 'applying',
    RESULTS: 'results',
};

Shopware.Component.register('swag-agentic-commerce-prepare', {
    template: useMtComponents() ? templateMt : templateSw,

    inject: ['ucpAdminApiService'],

    data() {
        return {
            phase: PHASE.LOADING,
            candidates: [],
            selection: {},
            isSelectionExpanded: false,
            searchTerm: '',
            progress: { done: 0, total: 0 },
            results: [],
            unsentIds: [],
            applyError: false,
            isCancelled: false,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        PHASE() {
            return PHASE;
        },

        selectedIds() {
            return selectedIds(this.candidates, this.selection);
        },

        selectedNames() {
            return this.candidates
                .filter((candidate) => this.selection[candidate.salesChannelId] === true)
                .map((candidate) => candidate.name)
                .join(', ');
        },

        filteredCandidates() {
            return filterCandidates(this.candidates, this.searchTerm);
        },

        allFilteredSelected() {
            return this.filteredCandidates.length > 0
                && this.filteredCandidates.every((candidate) => this.selection[candidate.salesChannelId] === true);
        },

        hasSingleCandidate() {
            return this.candidates.length === 1;
        },

        namesById() {
            return Object.fromEntries(this.candidates.map((candidate) => [candidate.salesChannelId, candidate.name]));
        },

        groupedResults() {
            return groupResults(this.results);
        },

        showSuccessOnly() {
            return this.groupedResults.allClean && !this.applyError;
        },

        failedIds() {
            return this.results
                .filter((result) => result.status === RESULT_FAILED)
                .map((result) => result.salesChannelId);
        },
    },

    created() {
        this.loadCandidates();
    },

    beforeUnmount() {
        this.stopApplying();
    },

    // Vue 2 compat on 6.5.
    beforeDestroy() {
        this.stopApplying();
    },

    methods: {
        loadCandidates() {
            this.phase = PHASE.LOADING;

            return this.ucpAdminApiService.getSetupOverview()
                .then((response) => {
                    this.candidates = response.data.data.candidates ?? [];
                    this.selection = Object.fromEntries(this.candidates.map((candidate) => [candidate.salesChannelId, true]));
                    this.phase = this.candidates.length === 0 ? PHASE.NOTHING_TO_DO : PHASE.REVIEW;
                })
                .catch(() => {
                    this.phase = PHASE.LOAD_ERROR;
                });
        },

        toggleSelectionExpanded() {
            this.isSelectionExpanded = !this.isSelectionExpanded;
        },

        setSelected(salesChannelId, checked) {
            this.selection = { ...this.selection, [salesChannelId]: checked === true };
        },

        setAllFilteredSelected(checked) {
            const selection = { ...this.selection };
            this.filteredCandidates.forEach((candidate) => {
                selection[candidate.salesChannelId] = checked === true;
            });
            this.selection = selection;
        },

        onSearch(term) {
            if (typeof term === 'string') {
                this.searchTerm = term;
            }
        },

        reloadStatus() {
            this.results = [];
            this.applyError = false;
            this.unsentIds = [];

            return this.loadCandidates();
        },

        improve() {
            return this.apply(this.selectedIds);
        },

        retryFailed() {
            return this.apply(this.failedIds);
        },

        async apply(ids) {
            if (ids.length === 0 || this.phase === PHASE.APPLYING) {
                return;
            }

            this.phase = PHASE.APPLYING;
            this.applyError = false;
            this.unsentIds = [];
            this.isCancelled = false;
            this.progress = { done: 0, total: ids.length };
            window.addEventListener('beforeunload', this.onBeforeUnload);

            const chunks = chunk(ids);
            for (let index = 0; index < chunks.length; index += 1) {
                if (this.isCancelled) {
                    return;
                }

                try {
                    const response = await this.ucpAdminApiService.prepareSalesChannels(chunks[index]);
                    this.results = mergeResults(this.results, response.data.data.results);
                    this.progress = { ...this.progress, done: this.progress.done + chunks[index].length };
                } catch {
                    this.applyError = true;
                    this.unsentIds = chunks.slice(index).flat();
                    break;
                }
            }

            window.removeEventListener('beforeunload', this.onBeforeUnload);
            this.phase = PHASE.RESULTS;
        },

        stopApplying() {
            this.isCancelled = true;
            window.removeEventListener('beforeunload', this.onBeforeUnload);
        },

        onBeforeUnload(event) {
            event.preventDefault();
            event.returnValue = '';
        },

        channelName(salesChannelId) {
            return this.namesById[salesChannelId] ?? salesChannelId;
        },

        backToOverview() {
            this.$router.push({ name: 'swag.agentic.commerce.index' });
        },

        openSalesChannel(salesChannelId) {
            this.$router.push({ name: 'sw.sales.channel.detail.agenticCommerce', params: { id: salesChannelId } });
        },
    },
});
