import { registerPage } from '@craftcms/cp';

// The pages of the plugin in the control panel: Inertia pages, so they're opened without reloading the control panel
registerPage('translations-admin/Messages', () => import('./pages/Messages.vue'));
registerPage('translations-admin/Export', () => import('./pages/Export.vue'));
registerPage('translations-admin/Import', () => import('./pages/Import.vue'));
registerPage('translations-admin/Utilities', () => import('./pages/Utilities.vue'));
