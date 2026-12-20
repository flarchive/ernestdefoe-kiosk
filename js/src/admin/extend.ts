import app from 'flarum/admin/app';
import Extend from 'flarum/common/extenders';
import KioskPage from './KioskPage';

const t = (key: string) => app.translator.trans(`ernestdefoe-kiosk.admin.permissions.${key}`);

export default [
  new Extend.Admin()
    .page(KioskPage)
    .permission(() => ({ icon: 'fas fa-store', label: t('read_paid'), permission: 'kiosk.readPaid' }), 'moderate', 60)
    .permission(() => ({ icon: 'fas fa-cash-register', label: t('sell'), permission: 'kiosk.sell' }), 'start', -10)
    .permission(() => ({ icon: 'fas fa-user-check', label: t('sell_trusted'), permission: 'kiosk.sellTrusted' }), 'start', -11)
    .permission(() => ({ icon: 'fas fa-eye-slash', label: t('ad_free'), permission: 'kiosk.adFree' }), 'view', -10),
];
