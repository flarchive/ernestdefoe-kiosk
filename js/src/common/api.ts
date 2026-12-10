import app from 'flarum/common/app';

export type Kind = 'one_off' | 'fixed_term' | 'recurring' | 'custom';
export type Interval = 'day' | 'week' | 'month' | 'year';

export interface Price {
  id: number;
  amountCents: number;
  currency: string;
  kind: Kind;
  interval: Interval | null;
  intervalCount: number;
  termDays: number | null;
  trialDays: number;
  seats: number;
}

export interface Unlock {
  type: string;
  targetId: number;
  label: string | null;
  url: string | null;
  missing?: boolean;
  teaser?: boolean | null;
}

export interface Product {
  id: number;
  name: string;
  slug: string;
  description: string | null;
  benefits: string[];
  icon: string | null;
  color: string | null;
  hidden: boolean;
  /** A member can't buy it again while they hold it. */
  onePerMember: boolean;
  unlocks: Unlock[];
  prices: Price[];
  /** Why the viewer cannot buy it now, or null. */
  refusal: null | 'unavailable' | 'sold_out' | 'login' | 'not_eligible';
  /** A member's listing: who is paid, and the ways they can be paid. */
  seller?: { id: number; username: string; displayName: string; avatarUrl: string | null; terms: string } | null;
  providers?: StoreMeta['providers'] | null;
  // Admin only:
  active?: boolean;
  buyerGroupIds?: number[];
  stock?: number | null;
  soldCount?: number;
  availableFrom?: string | null;
  availableUntil?: string | null;
  benefitsText?: string;
}

export interface Payment {
  id: number;
  amountCents: number;
  currency: string;
  status: 'completed' | 'refunded' | 'reversed';
  refundedCents: number;
  createdAt: string;
}

export interface Purchase {
  id: number;
  number: string;
  productId: number | null;
  productName: string;
  amountCents: number;
  currency: string;
  kind: Kind;
  interval: Interval | null;
  intervalCount: number;
  termDays: number | null;
  provider: string;
  mode: string | null;
  status: 'pending' | 'active' | 'canceled' | 'ended' | 'expired' | 'refunded' | 'awaiting';
  live: boolean;
  /** Waiting for a bank transfer: how to pay (the payer only), the reference and any proof sent. */
  transfer: Transfer | null;
  periodStart: string | null;
  periodEnd: string | null;
  cancelAtPeriodEnd: boolean;
  createdAt: string;
  paidAt: string | null;
  canCancel: boolean;
  /** Admin only: unfinished or refunded, so it may be deleted. */
  canDelete?: boolean;
  priceId: number | null;
  /** owner: theirs; giver: a gift they gave; seat: a team seat they were given. */
  role: 'owner' | 'giver' | 'seat';
  giftedBy: Person | null;
  giftedTo: Person | null;
  /** Who holds it, when that isn't the viewer. */
  owner: Person | null;
  couponCode: string | null;
  seats: number;
  seatHolders: Person[];
  unlocks: Unlock[];
  payments: Payment[];
  // Admin only:
  note?: string | null;
  providerRef?: string | null;
  user?: { id: number; username: string; displayName: string; avatarUrl: string | null; email: string } | null;
}

export interface Transfer {
  reference: string;
  expiresAt: string | null;
  proof: { file: 'image' | 'pdf' | null; note: string | null; at: string } | null;
  /** The account to pay into, and what the payee asks: the payer only. */
  details?: string;
  instructions?: string;
}

export interface Person {
  id: number;
  username: string;
  displayName: string;
}

export interface StoreMeta {
  owned: number[];
  /** product id => the order number of a bank transfer on the way for it */
  pending?: Record<string, string>;
  /** anyCurrency: it can take the forum's own currency (only a bank transfer can). */
  providers: { key: string; mode: string; recurring: boolean; anyCurrency?: boolean }[];
  termsUrl: string | null;
}

const url = (path: string) => app.forum.attribute<string>('apiUrl') + '/kiosk' + path;

export function call<T>(method: string, path: string, body?: object, params?: Record<string, unknown>): Promise<T> {
  return app.request<T>({ method, url: url(path), body: body ? { data: body } : undefined, params });
}

export const store = (lookup?: { type: string; id: number } | { seller: number }) =>
  call<{ data: Product[]; meta: StoreMeta }>('GET', '/store', undefined, lookup);
export interface CheckoutOptions {
  amount?: string;
  context?: { type: string; id: number };
  coupon?: string;
  giftTo?: string;
}

export const checkout = (priceId: number, provider: string, options: CheckoutOptions = {}) =>
  call<{ data: { url: string; number: string } }>('POST', '/checkout', { priceId, provider, ...options });
export const bump = (discussionId: number) => call<{ data: { bumpedAt: string; bumpsLeft: number } }>('POST', `/discussions/${discussionId}/bump`);
export const tips = (discussionId: number) =>
  call<{ data: { canTip: boolean; raised: { currency: string; totalCents: number; backers: number }[] } }>(
    'GET',
    `/discussions/${discussionId}/tips`
  );
export const myPurchases = () => call<{ data: Purchase[] }>('GET', '/purchases');
export const purchase = (number: string) => call<{ data: Purchase }>('GET', `/purchases/${number}`);
export const confirm = (number: string) => call<{ data: Purchase }>('POST', `/purchases/${number}/confirm`);
export const cancel = (number: string) => call<{ data: Purchase }>('POST', `/purchases/${number}/cancel`);
export const switchPlan = (number: string, priceId: number) =>
  call<{ data: Purchase | { url: string } }>('POST', `/purchases/${number}/switch`, { priceId });
export const addSeat = (number: string, username: string) => call<{ data: Purchase }>('POST', `/purchases/${number}/seats`, { username });
export const removeSeat = (number: string, userId: number) => call<{ data: Purchase }>('DELETE', `/purchases/${number}/seats/${userId}`);
export const checkCoupon = (priceId: number, code: string) =>
  call<{ data: { amountCents: number; currency: string } }>('POST', '/coupons/check', { priceId, code });

export interface SellerProviderStatus {
  key: string;
  status: 'connected' | 'pending' | null;
  hint: string | null;
  /** PayPal by email alone: one-time prices only. */
  byEmail?: boolean;
}

export interface Listing extends Product {
  review: null | 'pending' | 'rejected';
  reviewNote: string | null;
  active: boolean;
  sold: number;
}

export interface Sale {
  number: string;
  productName: string;
  amountCents: number;
  currency: string;
  feeCents: number;
  provider: string;
  status: Purchase['status'];
  createdAt: string;
  buyer: { username: string; displayName: string } | null;
  refundable: boolean;
}

export interface AwaitingSale extends Transfer {
  number: string;
  productName: string;
  amountCents: number;
  currency: string;
  createdAt: string;
  buyer: { username: string; displayName: string } | null;
}

export interface Selling {
  awaiting: AwaitingSale[];
  trusted: boolean;
  feePercent: number;
  terms: string;
  providers: SellerProviderStatus[];
  listings: Listing[];
  sales: Sale[];
}

export interface OwnItem {
  type: string;
  id: number;
  label: string;
  typeLabel: string;
}

type SellingReply = { data: Selling; meta?: { redirect: string | null } };

export const selling = {
  get: () => call<SellingReply>('GET', '/selling'),
  connect: (provider: string, fields: Record<string, string> = {}) => call<SellingReply>('POST', `/selling/accounts/${provider}`, fields),
  remove: (provider: string) => call<void>('DELETE', `/selling/accounts/${provider}`),
  terms: (terms: string) => call<SellingReply>('POST', '/selling/terms', { terms }),
  items: (q: string) => call<{ data: OwnItem[] }>('GET', '/selling/items', undefined, { q }),
  save: (id: number | null, body: object) => call<SellingReply>('POST', id ? `/selling/listings/${id}` : '/selling/listings', body),
  remove_listing: (id: number) => call<void>('DELETE', `/selling/listings/${id}`),
  refund: (number: string) => call<SellingReply>('POST', `/selling/sales/${number}/refund`),
};

/** Bank transfers: the payer's proof and cancel, and the admin's or seller's Mark paid. */
export const transfers = {
  paid: (number: string) => call<void>('POST', `/transfers/${number}/paid`),
  cancel: (number: string) => call<{ data: Purchase } | void>('POST', `/transfers/${number}/cancel`),
  proof: (number: string, file: File | null, note: string) => {
    const body = new FormData();
    if (file) body.append('proof', file);
    body.append('note', note);
    return app.request<{ data: Purchase }>({ method: 'POST', url: url(`/transfers/${number}/proof`), body, serialize: (raw: FormData) => raw });
  },
  proofUrl: (number: string) => url(`/transfers/${number}/proof`),
};

/**
 * Send the browser to a provider's page. 🚨 Only https: a member's own
 * payment server picks some of these addresses, and javascript: or data:
 * would run on the forum's origin.
 */
export function goTo(url: string | null | undefined): void {
  // The forum's own order page (a bank transfer) is fine on any scheme the forum runs.
  const own = app.forum.attribute<string>('baseUrl') + '/';
  if (url && !/\s/.test(url) && (/^https:\/\//i.test(url) || url.startsWith(own))) window.location.href = url;
  else app.alerts.show({ type: 'error' }, app.translator.trans('ernestdefoe-kiosk.forum.errors.provider_unavailable'));
}
