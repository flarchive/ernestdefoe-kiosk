/**
 * Astrolabe (ernestdefoe/astrolabe) writes numbers in the forum's chosen digits. It's optional, so
 * it is looked up when a number is shown rather than imported: without it (or with Western digits)
 * every number comes back exactly as Kiosk wrote it.
 */
interface AstrolabeApi {
  number(value: number | string): string;
  format?(value: number, options?: Intl.NumberFormatOptions): string | null;
}

function astrolabe(): AstrolabeApi | null {
  // Flarum's registry holds the module's default export itself (an object here); `false` without Astrolabe.
  const module = flarum.reg.checkModule('ernestdefoe-astrolabe', 'common/api') as (AstrolabeApi & { default?: AstrolabeApi }) | false;
  const api = module && (module.default || module);

  return api && typeof api.number === 'function' ? api : null;
}

/** The digits of `text` in the page's digits; separators and everything else untouched. */
export function digits(text: string): string {
  return astrolabe()?.number(text) ?? text;
}

/**
 * `value` with exactly `decimals` places, the way the page's language writes it in its digits
 * ("۲٬۵۰۰٫۰۰"), or null when the page uses Western digits (Kiosk then keeps its own text).
 */
export function localAmount(value: number, decimals: number): string | null {
  return astrolabe()?.format?.(value, { minimumFractionDigits: decimals, maximumFractionDigits: decimals }) ?? null;
}
