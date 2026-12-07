import type { webcrypto } from 'node:crypto';
import { expect } from '@playwright/test';
import { TestDataService } from '@shopware-ag/acceptance-test-suite';
import type { DataServiceOptions, FixtureTypes, SalesChannel, User } from '@shopware-ag/acceptance-test-suite';
import type { UcpConsole } from './UcpConsole';
import { readFeedTemplates } from './pluginSource';
import type { FeedTemplate } from './pluginSource';
import { WEBHOOK_CAPTURE_PATH } from './webhookCapture';
import type { WebhookCapture } from './webhookCapture';

/** Core's headless (API) sales channel type, `Defaults::SALES_CHANNEL_TYPE_API`. */
export const HEADLESS_SALES_CHANNEL_TYPE_ID = 'f183ee5650cf4bdb8a774337575067a6';
/** The plugin's product-feed type, `SwagAgenticCommerce::SALES_CHANNEL_TYPE_AGENTIC_COMMERCE`. */
export const FEED_SALES_CHANNEL_TYPE_ID = '5e29f9890c4d4d519a1c7f9d5c24b7c1';
export const COMPARISON_SALES_CHANNEL_TYPE_ID = 'ed535e5722134ac1aa6524f73e26881b';

export interface ProductFeed {
    feedChannel: SalesChannel
    productExportId: string
    exportUrl: string
}

export interface ProductFeedOptions {
    asComparison?: boolean
    includeVariants?: boolean
    trackingCodes?: { affiliateCode?: string, campaignCode?: string }
}

/**
 * Parent domain of the per-channel hosts that give a channel a root-path domain of its own. The
 * browser projects map it onto the `APP_URL` host with `--host-resolver-rules`; Node clients cannot
 * resolve it.
 */
export const OWN_HOST_PARENT_DOMAIN = 'ucp-acceptance.test';

/** `Defaults::LIVE_VERSION`. */
const LIVE_VERSION_ID = '0fa91ce3e96a4bc2be4bd9ce752c3425';

export const UCP_SALES_CHANNEL_TYPE_NOT_SUPPORTED = 'SWAG_AGENTIC_COMMERCE__UCP_SALES_CHANNEL_TYPE_NOT_SUPPORTED';

/** Mirrors `UcpConfig::toArray()`. */
export interface UcpConfigPayload {
    active: boolean
    profileDomain: string | null
    enabledCapabilities: string[]
    enabledTransports: string[]
    continueUrlTemplate: string | null
    platformPolicy: 'all' | 'listed'
    platformAllowlist: string[]
    remoteProfileAllowlist: string[]
    agentAllowlist: string[]
    embeddedAllowedOrigins: string[]
    embeddedFrameAncestors: string[]
    discoveryBudget: number
    catalogResultLimit: number
    webhookUrlOverride: string | null
    signaturePolicy: string
    idempotencyRequired: boolean
}

export const ALL_UCP_CAPABILITIES = ['catalog', 'cart', 'discount', 'checkout', 'order'];

const USER_CREATION_ATTEMPTS = 5;

/** MariaDB's "record has changed since last read" (snapshot isolation). */
const USER_INSERT_CONFLICT_CODE = '1020';

/**
 * Core revokes a user's refresh tokens when it inserts the user. The delete scans the whole
 * `refresh_token` table (no index on `user_id`), and MariaDB 11.6+ snapshot isolation rejects it
 * with error 1020 while other workers log in; core answers 500 and does not retry. Only that
 * conflict is retried, with a fresh user from `buildUser` and a growing, jittered pause, since
 * immediate retries were seen to fail again. Since 6.7.13.1 the insert rolls back with the
 * revocation; before, the user row is already committed, so a failed attempt whose user exists is
 * used. Returns the struct of the user that was stored.
 */
export async function createUserRetryingTokenConflicts<T extends { id: string }>(
    adminApi: FixtureTypes['AdminApiContext'],
    buildUser: () => T,
): Promise<T> {
    for (let attempt = 1; ; attempt++) {
        const user = buildUser();
        const response = await adminApi.post('user', { data: user });
        if (response.ok() || (await adminApi.get(`./user/${user.id}`)).ok()) {
            return user;
        }

        const code = response.status() >= 500 ? await UcpTestDataService.refusalCode(response).catch(() => null) : null;
        if (attempt === USER_CREATION_ATTEMPTS || code !== USER_INSERT_CONFLICT_CODE) {
            throw new Error(`POST /api/user failed (attempt ${attempt}): HTTP ${response.status()} ${response.statusText()} ${(await response.text()).slice(0, 2000)}`);
        }
        const pause = 250 * 2 ** (attempt - 1);
        await new Promise(resolve => setTimeout(resolve, pause + Math.random() * pause));
    }
}

export interface UcpSalesChannel {
    salesChannel: SalesChannel

    /** Base URL of the channel's only domain, trailing slash included; empty for a channel without one. */
    url: string
}

export type ExportProvider = 'open-ai' | 'google';

export interface ProductExportRecord {
    id: string
    provider: string
    fileName: string
    fileFormat: string
    headerTemplate: string | null
    bodyTemplate: string | null
    footerTemplate: string | null
}

export interface FeedSalesChannel {
    salesChannel: SalesChannel
    productExport: ProductExportRecord
}

export interface SalesChannelReadback {
    id: string
    configuration: Record<string, unknown> | null
    productExports: ProductExportRecord[]
}

export interface UcpSalesChannelListEntry {
    id: string
    name: string | null
    typeId: string
    transactional: boolean
    domains: { id: string, url: string }[]
    ucp: Record<string, unknown>
}

interface ApiErrorBody {
    errors?: { code?: string, detail?: string }[]
}

export type ProfileSigningKey = webcrypto.JsonWebKey & { kid: string };

/** The `/.well-known/ucp` document, as far as the specs read it. */
export interface UcpProfileDocument {
    ucp: {
        version: string
        /** `endpoint` is required for REST, MCP and A2A bindings only; an embedded binding has none (`service.json#/$defs/business_schema`). */
        services: Record<string, { transport: string, endpoint?: string }[]>
        capabilities: Record<string, { version: string, extends?: string[] | null }[]>
        payment_handlers: Record<string, { id: string }[]>
    }
    keys: { kid: string, alg: string, crv: string }[]
}

export interface UcpDataServiceOptions extends DataServiceOptions {
    appUrl: string
    baseConfig: FixtureTypes['SalesChannelBaseConfig']
    /** Host the shop fetches agent profiles from, allowlisted on every channel this service activates. */
    agentHost: string
    webContainerBaseUrl: string
    console?: UcpConsole
}

export class UcpTestDataService extends TestDataService {
    public readonly namePrefix: string = 'Test-';
    public readonly nameSuffix: string = '';

    private readonly appUrl: string;
    private readonly baseConfig: FixtureTypes['SalesChannelBaseConfig'];
    private readonly agentHost: string;
    private readonly webContainerBaseUrl: string;
    private readonly console?: UcpConsole;

    private readonly createdSalesChannelIds: string[] = [];
    /** Activation provisions a signing key, so only these channels have keys to delete. */
    private readonly activatedSalesChannelIds = new Set<string>();
    private readonly originalConfigBySalesChannelId = new Map<string, UcpConfigPayload>();

    constructor(AdminApiClient: FixtureTypes['AdminApiContext'], IdProvider: FixtureTypes['IdProvider'], options: UcpDataServiceOptions) {
        super(AdminApiClient, IdProvider, options);

        this.appUrl = options.appUrl;
        this.baseConfig = options.baseConfig;
        this.agentHost = options.agentHost;
        this.webContainerBaseUrl = options.webContainerBaseUrl.replace(/\/+$/, '') + '/';
        this.console = options.console;
    }

    wellKnownUrl(baseUrl: string): string {
        return `${baseUrl.replace(/\/+$/, '')}/.well-known/ucp`;
    }

    async createStorefrontSalesChannel(overrides: Partial<SalesChannel> = {}): Promise<UcpSalesChannel> {
        return this.createUcpSalesChannel(this.baseConfig.storefrontTypeId, overrides);
    }

    async createHeadlessSalesChannel(overrides: Partial<SalesChannel> = {}): Promise<UcpSalesChannel> {
        return this.createUcpSalesChannel(HEADLESS_SALES_CHANNEL_TYPE_ID, overrides);
    }

    async createFeedSalesChannel(overrides: Partial<SalesChannel> = {}): Promise<UcpSalesChannel> {
        return this.createUcpSalesChannel(FEED_SALES_CHANNEL_TYPE_ID, overrides);
    }

    /**
     * A storefront channel whose only domain is the root of a host of its own, so the real
     * `/.well-known/ucp` serves it. Fetch that document through a browser, see `OWN_HOST_PARENT_DOMAIN`.
     */
    async createStorefrontSalesChannelOnOwnHost(overrides: Partial<SalesChannel> = {}): Promise<UcpSalesChannel> {
        return this.createUcpSalesChannel(this.baseConfig.storefrontTypeId, overrides, (uuid) => {
            const appUrl = new URL(this.appUrl);

            return `${appUrl.protocol}//c${uuid}.${OWN_HOST_PARENT_DOMAIN}${appUrl.port ? `:${appUrl.port}` : ''}`;
        });
    }

    /**
     * A product-feed channel with its product export, built from the shipped template of `provider`
     * so the export already agrees with what the Administration aligns on load. The feed reads the
     * worker's storefront channel and gets no domain of its own.
     */
    async createFeedSalesChannelWithExport(provider: ExportProvider = 'open-ai', exportOverrides: Partial<ProductExportRecord> = {}): Promise<FeedSalesChannel> {
        const template = (await readFeedTemplates()).find(feedTemplate => feedTemplate.providerName === provider);
        if (template === undefined) {
            throw new Error(`No shipped product-export template for provider ${provider}.`);
        }

        const { id: productStreamId } = await this.createProductStream();

        const { uuid: productExportId } = this.IdProvider.getIdPair();
        const productExport: ProductExportRecord & Record<string, unknown> = {
            id: productExportId,
            productStreamId,
            storefrontSalesChannelId: this.defaultSalesChannel.id,
            salesChannelDomainId: await this.storefrontDomainId(),
            currencyId: this.defaultSalesChannel.currencyId,
            fileName: `agentic-commerce-${productExportId}.${template.fileFormat}`,
            accessKey: await this.generateProductExportAccessKey(),
            provider,
            fileFormat: template.fileFormat,
            encoding: template.encoding,
            // What every shipped template schedules.
            generateByCronjob: false,
            interval: 86400,
            includeVariants: false,
            headerTemplate: template.headerTemplate,
            bodyTemplate: template.bodyTemplate,
            footerTemplate: template.footerTemplate,
            ...exportOverrides,
        };

        const { salesChannel } = await this.createUcpSalesChannel(FEED_SALES_CHANNEL_TYPE_ID, { productExports: [productExport] } as Partial<SalesChannel>, null);

        return { salesChannel, productExport };
    }

    /** A dynamic product group, which every product export has to name; empty unless `filters` select products. */
    async createProductStream(filters: Record<string, unknown>[] = []): Promise<{ id: string, name: string }> {
        const { id: suffix, uuid: id } = this.IdProvider.getIdPair();
        const name = `${this.namePrefix}UCP-feed-${suffix}${this.nameSuffix}`;
        const response = await this.AdminApiClient.post('./product-stream', { data: { id, name, filters } });
        expect(response.ok(), await response.text()).toBeTruthy();
        this.addCreatedRecord('product_stream', id);

        return { id, name };
    }

    /** The domain of the worker's storefront channel, which every product export renders its links for. */
    private async storefrontDomainId(): Promise<string> {
        const response = await this.AdminApiClient.post('./search/sales-channel-domain', {
            data: { limit: 1, filter: [{ type: 'equals', field: 'salesChannelId', value: this.defaultSalesChannel.id }] },
        });
        expect(response.ok(), await response.text()).toBeTruthy();
        const [storefrontDomain] = ((await response.json()) as { data: { id: string }[] }).data;

        return storefrontDomain.id;
    }

    /** A product-export access key from core's generator, as the Administration gets one. */
    private async generateProductExportAccessKey(): Promise<string> {
        const response = await this.AdminApiClient.get('./_action/access-key/product-export');
        expect(response.ok(), await response.text()).toBeTruthy();

        return ((await response.json()) as { accessKey: string }).accessKey;
    }

    async createWebhookCaptureChannel(): Promise<WebhookCapture> {
        const { uuid } = this.IdProvider.getIdPair();
        const webContainerCaptureBaseUrl = `${this.webContainerBaseUrl}test-${uuid}/`;
        const appCaptureBaseUrl = `${this.appUrl}test-${uuid}/`;
        // Where the shop reaches itself on APP_URL, as in CI, both URLs are the same domain.
        const captureBaseUrls = [...new Set([webContainerCaptureBaseUrl, appCaptureBaseUrl])];

        await this.createUcpSalesChannel(this.baseConfig.storefrontTypeId, {
            domains: captureBaseUrls.map(captureBaseUrl => ({
                id: this.IdProvider.getIdPair().uuid,
                url: captureBaseUrl,
                languageId: this.baseConfig.currentLanguageId,
                snippetSetId: this.baseConfig.currentSnippetSetId,
                currencyId: this.baseConfig.currentCurrencyId,
            })),
        } as Partial<SalesChannel>, null);

        return { targetUrl: `${webContainerCaptureBaseUrl}${WEBHOOK_CAPTURE_PATH}`, readUrl: `${appCaptureBaseUrl}${WEBHOOK_CAPTURE_PATH}` };
    }

    /** Registers a channel a spec created through the Administration, so the cleanup deletes it. */
    adoptSalesChannel(salesChannelId: string): void {
        this.createdSalesChannelIds.push(salesChannelId);
    }

    async createUcpSalesChannel(
        typeId: string,
        overrides: Partial<SalesChannel> = {},
        domainUrl: ((uuid: string) => string) | null = uuid => `${this.appUrl}test-${uuid}/`,
    ): Promise<UcpSalesChannel> {
        const { id, uuid } = this.IdProvider.getIdPair();
        const { uuid: rootCategoryId } = this.IdProvider.getIdPair();
        const { uuid: customerGroupId } = this.IdProvider.getIdPair();
        const { uuid: domainId } = this.IdProvider.getIdPair();
        const domain = domainUrl === null ? null : domainUrl(uuid);
        const url = domain === null ? '' : domain.replace(/\/?$/, '/');

        const response = await this.AdminApiClient.post('./_action/sync', {
            data: {
                'write-sales-channel': {
                    entity: 'sales_channel',
                    action: 'upsert',
                    payload: [{
                        id: uuid,
                        name: `${this.namePrefix}UCP-${id}${this.nameSuffix}`,
                        typeId,
                        languageId: this.baseConfig.currentLanguageId,
                        currencyId: this.baseConfig.currentCurrencyId,
                        paymentMethodId: this.baseConfig.invoicePaymentMethodId,
                        shippingMethodId: this.baseConfig.defaultShippingMethod,
                        countryId: this.baseConfig.currentCountryId,
                        accessKey: `SWSC${uuid}`,
                        homeEnabled: true,
                        navigationCategory: {
                            id: rootCategoryId,
                            name: `${this.namePrefix}UCP-${id}${this.nameSuffix}`,
                            displayNestedProducts: true,
                            type: 'page',
                            productAssignmentType: 'product',
                        },
                        domains: domain === null
                            ? []
                            : [{
                                id: domainId,
                                url: domain,
                                languageId: this.baseConfig.currentLanguageId,
                                snippetSetId: this.baseConfig.currentSnippetSetId,
                                currencyId: this.baseConfig.currentCurrencyId,
                            }],
                        customerGroup: {
                            id: customerGroupId,
                            name: `${this.namePrefix}UCP-${id}${this.nameSuffix}`,
                        },
                        languages: [{ id: this.baseConfig.currentLanguageId }],
                        countries: [{ id: this.baseConfig.currentCountryId }],
                        shippingMethods: [{ id: this.baseConfig.defaultShippingMethod }],
                        paymentMethods: [{ id: this.baseConfig.invoicePaymentMethodId }],
                        currencies: [{ id: this.baseConfig.currentCurrencyId }],
                        ...overrides,
                    }],
                },
            },
        });
        expect(response.ok(), await response.text()).toBeTruthy();

        this.createdSalesChannelIds.push(uuid);
        this.addCreatedRecord('category', rootCategoryId);
        this.addCreatedRecord('customer_group', customerGroupId);

        const salesChannelResponse = await this.AdminApiClient.get(`./sales-channel/${uuid}`);
        expect(salesChannelResponse.ok(), await salesChannelResponse.text()).toBeTruthy();
        const { data: salesChannel } = (await salesChannelResponse.json()) as { data: SalesChannel };

        return { salesChannel, url };
    }

    /** The channel's stored `configuration` and its product exports, as the Admin API returns them. */
    async getSalesChannelReadback(salesChannelId: string): Promise<SalesChannelReadback> {
        const response = await this.AdminApiClient.post('./search/sales-channel', {
            data: { ids: [salesChannelId], associations: { productExports: {} } },
        });
        expect(response.ok(), await response.text()).toBeTruthy();
        const [salesChannel] = ((await response.json()) as { data: SalesChannelReadback[] }).data;

        return salesChannel;
    }

    /** The channel-scoped values of a system-config domain, e.g. `SwagAgenticCommerce.openAiProductExport`. */
    async getChannelSystemConfig(domain: string, salesChannelId: string): Promise<Record<string, unknown>> {
        const response = await this.AdminApiClient.get(`./_action/system-config?domain=${encodeURIComponent(domain)}&salesChannelId=${salesChannelId}`);
        expect(response.ok(), await response.text()).toBeTruthy();
        const values = (await response.json()) as Record<string, unknown> | unknown[];

        return Array.isArray(values) ? {} : values;
    }

    /** Writes channel-scoped system-config values; they are deleted together with the channel. */
    async setChannelSystemConfig(salesChannelId: string, values: Record<string, unknown>): Promise<void> {
        const response = await this.AdminApiClient.post('./_action/system-config/batch', { data: { [salesChannelId]: values } });
        expect(response.ok(), await response.text()).toBeTruthy();
    }

    /**
     * Records the feed channel a buyer came through for an order, as the storefront's
     * `referringSalesChannel` tracking does. The row cascades away with the order and the channel.
     */
    async attributeOrderToFeedChannel(orderId: string, feedSalesChannelId: string): Promise<void> {
        await this.writeTracking('sales_channel_tracking_order', { orderId, orderVersionId: LIVE_VERSION_ID, salesChannelId: feedSalesChannelId });
    }

    async attributeCustomerToFeedChannel(customerId: string, feedSalesChannelId: string): Promise<void> {
        await this.writeTracking('sales_channel_tracking_customer', { customerId, salesChannelId: feedSalesChannelId });
    }

    private async writeTracking(entity: string, payload: Record<string, string>): Promise<void> {
        const response = await this.AdminApiClient.post('./_action/sync', {
            data: { [`write-${entity}`]: { entity, action: 'upsert', payload: [{ id: this.IdProvider.getIdPair().uuid, ...payload }] } },
        });
        expect(response.ok(), await response.text()).toBeTruthy();
    }

    /**
     * A save through the Administration bypasses `saveUcpConfig()`; this registers the activation it
     * made, so the cleanup still deletes the signing key that activation provisioned.
     */
    markUcpActivated(salesChannelId: string): void {
        this.activatedSalesChannelIds.add(salesChannelId);
    }

    /** `interval: 0` makes core regenerate the file on every request; otherwise a cached file outlives product changes. */
    async createProductFeed(template: FeedTemplate, productIds: string[], options: ProductFeedOptions = {}): Promise<ProductFeed> {
        const { uuid: productExportId } = this.IdProvider.getIdPair();
        const { id: productStreamId } = await this.createProductStream([{ type: 'equalsAny', field: 'id', value: productIds.join('|') }]);

        const { salesChannel: feedChannel } = await this.createUcpSalesChannel(
            options.asComparison ? COMPARISON_SALES_CHANNEL_TYPE_ID : FEED_SALES_CHANNEL_TYPE_ID,
            options.trackingCodes ? { configuration: options.trackingCodes } : {},
        );

        const accessKey = await this.generateProductExportAccessKey();
        const fileName = `${this.namePrefix}feed-${productExportId}.${template.fileFormat}`;
        const productExportCreation = await this.AdminApiClient.post('./product-export', {
            data: {
                id: productExportId,
                productStreamId,
                salesChannelId: feedChannel.id,
                storefrontSalesChannelId: this.defaultSalesChannel.id,
                salesChannelDomainId: await this.storefrontDomainId(),
                currencyId: this.defaultSalesChannel.currencyId,
                provider: options.asComparison ? null : template.providerName,
                fileName,
                accessKey,
                encoding: template.encoding,
                fileFormat: template.fileFormat,
                includeVariants: options.includeVariants ?? false,
                generateByCronjob: false,
                interval: 0,
                headerTemplate: template.headerTemplate,
                bodyTemplate: template.bodyTemplate,
                footerTemplate: template.footerTemplate,
            },
        });
        expect(productExportCreation.ok(), await productExportCreation.text()).toBeTruthy();

        return {
            feedChannel,
            productExportId,
            exportUrl: `${this.appUrl}store-api/product-export/${accessKey}/${fileName}`,
        };
    }

    async saveFeedSettings(feedChannelId: string, values: Record<string, unknown>): Promise<void> {
        const settingsSave = await this.AdminApiClient.post(`./_action/system-config?salesChannelId=${feedChannelId}`, { data: values });
        expect(settingsSave.ok(), await settingsSave.text()).toBeTruthy();
    }

    async listUcpSalesChannels(): Promise<UcpSalesChannelListEntry[]> {
        const response = await this.AdminApiClient.get('./_admin/ucp/sales-channels');
        expect(response.ok(), await response.text()).toBeTruthy();

        return ((await response.json()) as { data: UcpSalesChannelListEntry[] }).data;
    }

    async getUcpConfig(salesChannelId: string): Promise<UcpConfigPayload> {
        const response = await this.AdminApiClient.get(`./_admin/ucp/sales-channels/${salesChannelId}/config`);
        expect(response.ok(), await response.text()).toBeTruthy();

        return ((await response.json()) as { data: UcpConfigPayload }).data;
    }

    async getProfilePreview(salesChannelId: string): Promise<UcpProfileDocument['ucp']> {
        return (await this.readSavedProfile(salesChannelId)).ucp;
    }

    async getProfileSigningKeys(salesChannelId: string): Promise<ProfileSigningKey[]> {
        return (await this.readSavedProfile(salesChannelId)).keys;
    }

    private async readSavedProfile(salesChannelId: string): Promise<Pick<UcpProfileDocument, 'ucp'> & { keys: ProfileSigningKey[] }> {
        const savedProfileResponse = await this.AdminApiClient.get(`./_admin/ucp/sales-channels/${salesChannelId}/profile-preview`);
        expect(savedProfileResponse.ok(), await savedProfileResponse.text()).toBeTruthy();

        return ((await savedProfileResponse.json()) as { data: Pick<UcpProfileDocument, 'ucp'> & { keys: ProfileSigningKey[] } }).data;
    }

    /**
     * Raw config write. The route merges the payload over the stored row, so a partial payload is
     * fine. Returns the response unasserted, for specs that expect a refusal.
     */
    async saveUcpConfig(salesChannelId: string, payload: Partial<UcpConfigPayload>) {
        if (!this.createdSalesChannelIds.includes(salesChannelId) && !this.originalConfigBySalesChannelId.has(salesChannelId)) {
            this.originalConfigBySalesChannelId.set(salesChannelId, await this.getUcpConfig(salesChannelId));
        }

        const configWrite = await this.AdminApiClient.fetch(`./_admin/ucp/sales-channels/${salesChannelId}/config`, { method: 'PUT', data: payload });
        if (configWrite.ok() && payload.active === true) {
            this.activatedSalesChannelIds.add(salesChannelId);
        }

        return configWrite;
    }

    /**
     * The URL of the embedded cart or checkout page with an `ec_auth` token the plugin issued for
     * it through the admin API; without the token the page refuses to show the resource.
     */
    async embeddedPageUrl(salesChannelId: string, salesChannelUrl: string, type: 'cart' | 'checkout', id: string): Promise<string> {
        const issued = await this.AdminApiClient.fetch(`./_admin/ucp/sales-channels/${salesChannelId}/embedded-auth`, { method: 'POST', data: { type, id } });
        expect(issued.ok(), await issued.text()).toBeTruthy();
        const { data } = (await issued.json()) as { data: { token: string } };

        return `${salesChannelUrl}ucp/embedded/${type}/${id}?ec_auth=${encodeURIComponent(data.token)}`;
    }

    /**
     * Turns UCP on with every capability, the REST transport and the agent host allowlisted, so
     * the worker's agent profile passes the SDK's per-channel host checks.
     */
    async activateUcp(salesChannelId: string, overrides: Partial<UcpConfigPayload> = {}): Promise<UcpConfigPayload> {
        const response = await this.saveUcpConfig(salesChannelId, {
            active: true,
            enabledCapabilities: ALL_UCP_CAPABILITIES,
            enabledTransports: ['rest'],
            // A new channel defaults to `all`; the suite states its gate, so refusals stay about the lists.
            platformPolicy: 'listed',
            platformAllowlist: [this.agentHost],
            remoteProfileAllowlist: [this.agentHost],
            agentAllowlist: [this.agentHost],
            ...overrides,
        });
        expect(response.ok(), await response.text()).toBeTruthy();

        return ((await response.json()) as { data: UcpConfigPayload }).data;
    }

    /** A user created through `createUserRetryingTokenConflicts()` and registered for cleanup. */
    async createUserRetryingTokenConflicts(overrides: Partial<User> = {}): Promise<User> {
        const { localeId } = await this.getLanguageById(this.defaultSalesChannel.languageId);
        const user = await createUserRetryingTokenConflicts(this.AdminApiClient, () => this.getBasicUserStruct(localeId, overrides) as User);
        this.addCreatedRecord('user', user.id);

        return { ...await this.getUserById(user.id), password: user.password };
    }

    /** The error code of a refused config write, or null when the response carries none. */
    static async refusalCode(response: { json(): Promise<unknown> }): Promise<string | null> {
        const body = (await response.json()) as ApiErrorBody;

        return body.errors?.[0]?.code ?? null;
    }

    /**
     * Every step runs even when an earlier one fails: a channel left behind blocks the ATS
     * registry from deleting its category and customer group.
     */
    async cleanUpUcpEntities(): Promise<void> {
        if (!this.shouldCleanUp) {
            return;
        }

        const failures: string[] = [];

        for (const [salesChannelId, originalConfig] of this.originalConfigBySalesChannelId) {
            const restore = await this.AdminApiClient.fetch(`./_admin/ucp/sales-channels/${salesChannelId}/config`, {
                method: 'PUT',
                data: originalConfig,
            });
            if (!restore.ok()) {
                failures.push(`restoring the UCP config of ${salesChannelId}: ${restore.status()} ${await restore.text()}`);
            }
        }

        const keyedSalesChannelIds = this.createdSalesChannelIds.filter(id => this.activatedSalesChannelIds.has(id));
        if (keyedSalesChannelIds.length > 0 && !this.console?.isAvailable()) {
            console.warn(
                `UCP console unavailable (${this.console?.describe() ?? 'none configured'}), signing keys left in ucp_signing_keys for sales channels: ${keyedSalesChannelIds.join(', ')}`,
            );
        }
        else if (this.console) {
            for (const salesChannelId of keyedSalesChannelIds) {
                try {
                    for (const signingKey of this.console.listSigningKeys(salesChannelId)) {
                        this.console.deleteSigningKey(salesChannelId, signingKey.kid);
                    }
                }
                catch (error) {
                    failures.push(`deleting the signing keys of ${salesChannelId}: ${error instanceof Error ? error.message : String(error)}`);
                }
            }
        }

        // A purchase in a created channel leaves an order and a guest customer that block deleting the channel.
        for (const entity of ['order', 'customer']) {
            const failure = await this.deleteRecordsOfCreatedSalesChannels(entity);
            if (failure !== null) {
                failures.push(failure);
            }
        }

        if (this.createdSalesChannelIds.length > 0) {
            const deletion = await this.AdminApiClient.post('./_action/sync', {
                data: {
                    'delete-sales-channel': {
                        entity: 'sales_channel',
                        action: 'delete',
                        payload: this.createdSalesChannelIds.map(id => ({ id })),
                    },
                },
            });
            if (!deletion.ok()) {
                failures.push(`deleting the created sales channels: ${deletion.status()} ${await deletion.text()}`);
            }
        }

        if (failures.length > 0) {
            throw new Error(`UCP test data cleanup failed:\n- ${failures.join('\n- ')}`);
        }
    }

    private async deleteRecordsOfCreatedSalesChannels(entity: string): Promise<string | null> {
        if (this.createdSalesChannelIds.length === 0) {
            return null;
        }

        const matchingRecordIdsResponse = await this.AdminApiClient.post(`./search-ids/${entity}`, {
            data: { filter: [{ type: 'equalsAny', field: 'salesChannelId', value: this.createdSalesChannelIds }] },
        });
        if (!matchingRecordIdsResponse.ok()) {
            return `finding the ${entity} records of the created sales channels: ${matchingRecordIdsResponse.status()} ${await matchingRecordIdsResponse.text()}`;
        }

        const recordIds = ((await matchingRecordIdsResponse.json()) as { data: string[] }).data;
        if (recordIds.length === 0) {
            return null;
        }

        const recordDeletionResult = await this.AdminApiClient.post('./_action/sync', {
            data: { [`delete-${entity}`]: { entity, action: 'delete', payload: recordIds.map(id => ({ id })) } },
        });

        return recordDeletionResult.ok() ? null : `deleting the ${entity} records of the created sales channels: ${recordDeletionResult.status()} ${await recordDeletionResult.text()}`;
    }
}
