import header from './header.xml.twig.js';
import body from './body.xml.twig.js';
import footer from './footer.xml.twig.js';

Shopware.Service('exportTemplateService').registerProductExportTemplate({
    name: 'meta',
    translationKey: 'sw-sales-channel.detail.agenticCommerce.templates.template-label.meta',
    salesChannelTypeId: Shopware.Defaults.agenticCommerceTypeId,
    providerName: 'meta',
    headerTemplate: header.trim(),
    bodyTemplate: body,
    footerTemplate: footer.trim(),
    encoding: 'UTF-8',
    fileFormat: 'xml',
    // Meta groups variants by item_group_id and expects no row for the parent product.
    includeVariants: true,
    generateByCronjob: false,
    interval: 86400,
});
