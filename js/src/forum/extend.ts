import Extend from 'flarum/common/extenders';
import Purchase from './models/Purchase';
import { PurchaseNotification } from './notifications';

/* The pages are their own chunks, fetched the first time one is opened. */
export default [
  new Extend.Store().add('kiosk-purchases', Purchase),

  new Extend.Routes()
    .add('kiosk.store', '/store', () => import('./pages/StorePage'))
    .add('kiosk.purchases', '/store/purchases', () => import('./pages/PurchasesPage'))
    .add('kiosk.return', '/store/return/:number', () => import('./pages/ReturnPage'))
    .add('kiosk.selling', '/store/selling', () => import('./pages/SellingPage')),

  new Extend.Notification().add('kioskPurchase', PurchaseNotification),
];
