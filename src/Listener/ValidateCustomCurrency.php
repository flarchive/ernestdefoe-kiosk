<?php

namespace ErnestDefoe\Kiosk\Listener;

use ErnestDefoe\Kiosk\Service\Currency;
use Flarum\Foundation\ValidationException;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\Event\Saving;

/**
 * The custom currency's code is what prices and orders store (three letters),
 * so a wrong one is refused when the admin saves, not found later. Blank turns
 * the custom currency off.
 */
class ValidateCustomCurrency
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function handle(Saving $event): void
    {
        $key = Currency::PREFIX.'code';
        if (array_key_exists($key, $event->settings)) {
            $code = strtoupper(trim((string) $event->settings[$key]));
            if ($code !== '' && ! Currency::validCode($code)) {
                throw new ValidationException(['customCurrency' => $this->translator->trans('ernestdefoe-kiosk.admin.errors.custom_currency_code')]);
            }
            $event->settings[$key] = $code;
        }

        // The two separators can't be the same mark, or 1,234,50 can't be read.
        $thousands = (string) ($event->settings[Currency::PREFIX.'thousands'] ?? '');
        $decimal = (string) ($event->settings[Currency::PREFIX.'decimal'] ?? '');
        if (($thousands !== '' && ! isset(Currency::THOUSANDS[$thousands])) || ($decimal !== '' && ! isset(Currency::DECIMAL[$decimal]))
            || ($thousands !== '' && $thousands === $decimal)) {
            throw new ValidationException(['customCurrency' => $this->translator->trans('ernestdefoe-kiosk.admin.errors.custom_currency_separators')]);
        }

        $decimals = Currency::PREFIX.'decimals';
        if (array_key_exists($decimals, $event->settings)) {
            $event->settings[$decimals] = (string) max(0, min(4, (int) $event->settings[$decimals]));
        }
    }
}
