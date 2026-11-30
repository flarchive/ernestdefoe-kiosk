<?php

namespace Ernestdefoe\Kiosk\Service;

use Ernestdefoe\Kiosk\Model\Money;
use Flarum\Settings\SettingsRepositoryInterface;

/**
 * The currencies prices can be in: the real ones Kiosk takes (Money) and the
 * forum's own custom currency, when the admin set one. A custom currency has a
 * three-letter code (what prices and orders store), a symbol, an optional name,
 * 0–4 decimal places, and the symbol before or after the amount. Only bank
 * transfer can take it: no provider knows it.
 *
 * Formatting matches js/src/common/money.ts exactly, so an email says what the
 * page said.
 */
class Currency
{
    public const PREFIX = 'ernestdefoe-kiosk.custom_currency_';

    /** The separators an admin can choose: setting value => character. The space never breaks a line. */
    public const THOUSANDS = ['comma' => ',', 'dot' => '.', 'space' => "\u{00A0}", 'apostrophe' => "'", 'none' => ''];
    public const DECIMAL = ['dot' => '.', 'comma' => ','];

    public function __construct(private SettingsRepositoryInterface $settings)
    {
    }

    /** Whether this is a usable custom code: three letters, not a real currency Kiosk takes. */
    public static function validCode(string $code): bool
    {
        return (bool) preg_match('/^[A-Z]{3}$/', $code) && ! in_array($code, Money::CURRENCIES, true);
    }

    /** @return array{code: string, symbol: string, name: string, decimals: int, after: bool, space: bool, thousands: string, decimal: string}|null */
    public function custom(): ?array
    {
        // Read each time, no memo: the settings are already in memory, and a memo
        // would outlive an admin's change in a long-lived worker.
        $code = strtoupper(trim((string) $this->settings->get(self::PREFIX.'code')));

        return self::validCode($code) ? [
            'code' => $code,
            'symbol' => mb_substr(trim((string) $this->settings->get(self::PREFIX.'symbol')), 0, 10) ?: $code,
            'name' => mb_substr(trim((string) $this->settings->get(self::PREFIX.'name')), 0, 60),
            'decimals' => max(0, min(4, (int) $this->settings->get(self::PREFIX.'decimals'))),
            'after' => $this->settings->get(self::PREFIX.'position') === 'after',
            'space' => (bool) $this->settings->get(self::PREFIX.'space'),
            'thousands' => self::THOUSANDS[(string) $this->settings->get(self::PREFIX.'thousands')] ?? ',',
            'decimal' => self::DECIMAL[(string) $this->settings->get(self::PREFIX.'decimal')] ?? '.',
        ] : null;
    }

    public function isCustom(string $currency): bool
    {
        return ($custom = $this->custom()) !== null && strtoupper($currency) === $custom['code'];
    }

    /** @return list<string> every code a new price or coupon may use */
    public function codes(): array
    {
        $custom = $this->custom();

        return $custom ? [...Money::CURRENCIES, $custom['code']] : Money::CURRENCIES;
    }

    public function decimals(string $currency): int
    {
        return $this->isCustom($currency) ? $this->custom()['decimals'] : Money::decimals($currency);
    }

    /** "19.99" → 1999 (rounded, never truncated: 19.99 * 100 is 1998.999… in floating point). */
    public function toMinor(mixed $value, string $currency): ?int
    {
        if (! is_numeric($value) || (float) $value < 0) {
            return null;
        }

        return (int) round((float) $value * 10 ** $this->decimals($currency));
    }

    /** 1999 → "19.99" in the currency's decimal places. */
    public function toDecimal(int $minor, string $currency): string
    {
        $d = $this->decimals($currency);

        return number_format($minor / 10 ** $d, $d, '.', '');
    }

    /**
     * What a member reads: "₼ 1,234.50", "1.234,50 ₼" and so on for the custom
     * currency (as the admin set it), "12.50 EUR" for a real one.
     */
    public function format(int $minor, string $currency): string
    {
        if (! $this->isCustom($currency)) {
            return $this->toDecimal($minor, $currency).' '.strtoupper($currency);
        }

        $c = $this->custom();
        $number = number_format($minor / 10 ** $c['decimals'], $c['decimals'], $c['decimal'], $c['thousands']);
        $gap = $c['space'] ? ' ' : '';

        return $c['after'] ? $number.$gap.$c['symbol'] : $c['symbol'].$gap.$number;
    }
}
