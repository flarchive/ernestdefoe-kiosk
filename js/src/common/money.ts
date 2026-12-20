import app from 'flarum/common/app';
import extractText from 'flarum/common/utils/extractText';
import { t } from './t';
import { digits, localAmount } from './astrolabe';
import type { Kind, Interval } from './api';

const ZERO_DECIMAL = ['JPY', 'HUF', 'TWD', 'KRW', 'CLP', 'VND', 'ISK', 'UGX', 'XAF', 'XOF'];

/** The forum's own currency (Service\Currency), or null when the admin set none. */
export interface CustomCurrency {
  code: string;
  symbol: string;
  name: string;
  decimals: number;
  after: boolean;
  space: boolean;
  /** The characters themselves (Service\Currency::THOUSANDS / DECIMAL). */
  thousands: string;
  decimal: string;
}

export const customCurrency = (): CustomCurrency | null => app.forum.attribute<CustomCurrency | null>('kioskCustomCurrency') || null;

const isCustom = (currency: string) => customCurrency()?.code === currency;

/** The separators an admin can choose (Service\Currency::THOUSANDS / DECIMAL): setting value => character. */
export const THOUSANDS: Record<string, string> = { comma: ',', dot: '.', space: '\u00A0', apostrophe: "'", none: '' };
export const DECIMAL: Record<string, string> = { dot: '.', comma: ',' };

/** Decimal places: the custom currency's own, 0 for yen and the like, else 2. */
export function decimals(currency: string): number {
  const custom = customCurrency();
  if (custom && custom.code === currency) return custom.decimals;
  return ZERO_DECIMAL.includes(currency) ? 0 : 2;
}

/** Minor units → the amount a person types ("12.50"). */
export const toAmount = (minor: number, currency: string): string => String(minor / 10 ** decimals(currency));

/** What a person typed ("12.5") → minor units. */
export const toMinor = (amount: string, currency: string): number => Math.round(parseFloat(amount || '0') * 10 ** decimals(currency));

/**
 * The custom currency the way the admin set it: "₼ 1,234.50", "1.234,50 ₼"…
 * 🚨 Same rule as Service\Currency::format (number_format with the admin's
 * separators), so an email says what the page said.
 *
 * With Astrolabe writing the page in other digits, the amount takes that language's own
 * separators too (Latin "." and "," beside Persian digits read as other digits): the symbol, its
 * side and the space stay as the admin set them. `local: false` keeps the admin's separators
 * (the admin's own preview of them).
 */
export function customMoney(cents: number, custom: CustomCurrency, local = true): string {
  const value = cents / 10 ** custom.decimals;
  const [whole, fraction] = value.toFixed(custom.decimals).split('.');
  const number =
    (local ? localAmount(value, custom.decimals) : null) ??
    digits(whole.replace(/\B(?=(\d{3})+(?!\d))/g, custom.thousands) + (fraction ? custom.decimal + fraction : ''));
  const gap = custom.space ? ' ' : '';

  return custom.after ? number + gap + custom.symbol : custom.symbol + gap + number;
}

/** 1999, "USD" → "$19.99" in the reader's locale; the custom currency as the admin set it. */
export function money(cents: number, currency: string): string {
  const custom = customCurrency();
  if (custom && isCustom(currency)) return customMoney(cents, custom);

  const decimals = ZERO_DECIMAL.includes(currency) ? 0 : 2;
  const value = decimals ? cents / 100 : cents;

  try {
    return new Intl.NumberFormat(app.translator.getLocale() || undefined, { style: 'currency', currency, minimumFractionDigits: decimals }).format(
      value
    );
  } catch {
    return `${value.toFixed(decimals)} ${currency}`;
  }
}

/** "$5 / month", "$50 / year", "$10 for 30 days", "$120 once" — plain words, no billing jargon. */
export function priceLabel(p: {
  amountCents: number;
  currency: string;
  kind: Kind;
  interval: Interval | null;
  intervalCount: number;
  termDays: number | null;
}): string {
  const amount = money(p.amountCents, p.currency);

  if (p.kind === 'recurring') {
    return extractText(
      t(p.intervalCount > 1 ? `lib.price.every_n_${p.interval}` : `lib.price.per_${p.interval}`, { amount, count: p.intervalCount })
    );
  }
  if (p.kind === 'fixed_term') return extractText(t('lib.price.for_days', { amount, count: p.termDays || 0 }));
  if (p.kind === 'custom') return extractText(t('lib.price.custom', { amount }));

  return extractText(t('lib.price.once', { amount }));
}

/** A date in the reader's locale, or '' for none. */
export function date(iso: string | null | undefined): string {
  if (!iso) return '';
  const d = new Date(iso);

  return isNaN(d.getTime()) ? '' : d.toLocaleDateString(app.translator.getLocale() || undefined, { year: 'numeric', month: 'long', day: 'numeric' });
}

/** Every real currency Kiosk takes (Money::CURRENCIES). */
export const CURRENCIES = [
  'USD',
  'EUR',
  'GBP',
  'CAD',
  'AUD',
  'NZD',
  'CHF',
  'SEK',
  'NOK',
  'DKK',
  'PLN',
  'CZK',
  'HUF',
  'JPY',
  'MXN',
  'BRL',
  'SGD',
  'HKD',
  'TWD',
  'ILS',
  'PHP',
  'THB',
  'MYR',
];

/** What a price may be in: the real currencies, and the forum's own when it has one. */
export function currencies(): string[] {
  const custom = customCurrency();
  return custom ? [...CURRENCIES, custom.code] : CURRENCIES;
}
