import './component/swag-agentic-commerce-findings';
import './page/swag-agentic-commerce-index';
import './page/swag-agentic-commerce-prepare';
import { resolveSettingsGroup } from './settings-group';

Shopware.Module.register('swag-agentic-commerce', {
    type: 'plugin',
    name: 'swag-agentic-commerce',
    title: 'swag-agentic-commerce.general.mainMenuItemGeneral',
    description: 'swag-agentic-commerce.general.descriptionTextModule',
    color: '#9AA8B5',
    icon: 'regular-sparkles',

    routes: {
        index: {
            component: 'swag-agentic-commerce-index',
            path: 'index',
            meta: {
                parentPath: 'sw.settings.index',
                privilege: 'ucp.editor',
            },
        },
        prepare: {
            component: 'swag-agentic-commerce-prepare',
            path: 'prepare',
            meta: {
                parentPath: 'swag.agentic.commerce.index',
                privilege: 'ucp.editor',
            },
        },
    },

    settingsItem: {
        group: resolveSettingsGroup(),
        to: 'swag.agentic.commerce.index',
        icon: 'regular-sparkles',
        privilege: 'ucp.editor',
    },
});
