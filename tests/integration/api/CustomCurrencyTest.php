<?php

namespace Ernestdefoe\Kiosk\Tests\integration\api;

use Ernestdefoe\Kiosk\Notification\PurchaseBlueprint;
use Ernestdefoe\Kiosk\Model\Purchase;
use Ernestdefoe\Kiosk\Service\Currency;
use Ernestdefoe\Kiosk\Tests\integration\KioskTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The forum's own currency (suggested by a forum selling in a local unit):
 * a code, a symbol, 0–4 decimals, the symbol before or after. Prices in it can
 * only be paid by bank transfer.
 */
class CustomCurrencyTest extends KioskTestCase
{
    private const P = 'ernestdefoe-kiosk.custom_currency_';

    /** Fake test details: nothing here is a real account. */
    private function bankOn(): void
    {
        $this->setting('ernestdefoe-kiosk.bank_enabled', '1');
        $this->setting('ernestdefoe-kiosk.bank_details', "Example Forum Ltd\nTest Bank\nIBAN XX00 TEST 0000 0000 0000");
    }

    private function custom(int $decimals = 2, string $position = 'before', bool $space = true, string $thousands = 'comma', string $decimal = 'dot'): void
    {
        $this->setting(self::P.'thousands', $thousands);
        $this->setting(self::P.'decimal', $decimal);
        $this->setting(self::P.'code', 'XCU');
        $this->setting(self::P.'symbol', '₼');
        $this->setting(self::P.'name', 'Credits');
        $this->setting(self::P.'decimals', (string) $decimals);
        $this->setting(self::P.'position', $position);
        $this->setting(self::P.'space', $space ? '1' : '');
    }

    private function saveSettings(array $settings): int
    {
        return $this->send($this->request('POST', '/api/settings', ['authenticatedAs' => 1, 'json' => $settings]))->getStatusCode();
    }

    #[Test]
    public function the_code_must_be_three_letters_and_not_a_real_currency(): void
    {
        $this->assertSame(422, $this->saveSettings([self::P.'code' => 'USD']));
        $this->assertSame(422, $this->saveSettings([self::P.'code' => 'X1Z']));
        $this->assertSame(422, $this->saveSettings([self::P.'code' => 'XCUX']));
        $this->assertSame(204, $this->saveSettings([self::P.'code' => 'xcu', self::P.'decimals' => '9']));
        $this->assertSame('XCU', $this->db()->table('settings')->where('key', self::P.'code')->value('value'));
        $this->assertSame('4', $this->db()->table('settings')->where('key', self::P.'decimals')->value('value'));
        $this->assertSame(204, $this->saveSettings([self::P.'code' => '']), 'Blank turns it off');

        // The separators: one of the offered marks each, and never the same one.
        $this->assertSame(422, $this->saveSettings([self::P.'thousands' => 'comma', self::P.'decimal' => 'comma']));
        $this->assertSame(422, $this->saveSettings([self::P.'thousands' => 'semicolon', self::P.'decimal' => 'dot']));
        $this->assertSame(204, $this->saveSettings([self::P.'thousands' => 'dot', self::P.'decimal' => 'comma']));
    }

    #[Test]
    public function without_one_the_forum_gets_null_and_prices_refuse_the_code(): void
    {
        $this->assertNull($this->json($this->api('GET', '', self::BUYER))['data']['attributes']['kioskCustomCurrency']);

        $price = [['kind' => 'one_off', 'amount' => '12', 'currency' => 'XCU']];
        $this->assertSame(422, $this->api('POST', '/kiosk/admin/products', 1, ['name' => 'Local', 'unlocks' => [['type' => 'group', 'targetId' => self::GOLD]], 'prices' => $price])->getStatusCode());
    }

    #[Test]
    public function the_forum_is_told_about_it_when_one_is_set(): void
    {
        $this->custom();
        $this->assertSame(
            ['code' => 'XCU', 'symbol' => '₼', 'name' => 'Credits', 'decimals' => 2, 'after' => false, 'space' => true, 'thousands' => ',', 'decimal' => '.'],
            $this->json($this->api('GET', '', self::BUYER))['data']['attributes']['kioskCustomCurrency']
        );
    }

    #[Test]
    public function prices_and_coupons_take_the_code_while_it_is_set(): void
    {
        $price = [['kind' => 'one_off', 'amount' => '12.3456', 'currency' => 'XCU']];
        $this->custom(4);
        $product = $this->product([['type' => 'group', 'targetId' => self::GOLD]], $price);
        $this->assertSame(123456, $product['prices'][0]['amountCents'], 'Four decimal places');

        $coupon = $this->api('POST', '/kiosk/admin/coupons', 1, ['code' => 'local', 'kind' => 'amount', 'value' => '1.5', 'currency' => 'XCU']);
        $this->assertSame(201, $coupon->getStatusCode(), (string) $coupon->getBody());
        $this->assertSame(15000, (int) $this->db()->table('kiosk_coupons')->value('value'));
    }

    #[Test]
    public function only_a_bank_transfer_takes_it(): void
    {
        $this->bankOn();
        $this->custom(0);
        $product = $this->product([['type' => 'group', 'targetId' => self::GOLD]], [['kind' => 'one_off', 'amount' => '5000', 'currency' => 'XCU']]);

        $providers = $this->json($this->api('GET', '/kiosk/store', self::BUYER))['meta']['providers'];
        $this->assertSame(['paypal' => false, 'stripe' => false, 'bank' => true], array_column($providers, 'anyCurrency', 'key'));

        $paypal = $this->api('POST', '/kiosk/checkout', self::BUYER, ['priceId' => $product['prices'][0]['id'], 'provider' => 'paypal']);
        $this->assertSame(422, $paypal->getStatusCode());
        $this->assertStringContainsString('errors.provider_unavailable', (string) $paypal->getBody());
        $this->assertSame([], $this->paypal->asked(), 'PayPal is never asked');

        $bank = $this->api('POST', '/kiosk/checkout', self::BUYER, ['priceId' => $product['prices'][0]['id'], 'provider' => 'bank']);
        $this->assertSame(200, $bank->getStatusCode(), (string) $bank->getBody());

        // The order email says it the way the page does.
        $purchase = Purchase::query()->where('number', $this->json($bank)['data']['number'])->firstOrFail();
        $this->assertSame('₼ 5,000', (new PurchaseBlueprint($purchase, 'awaiting'))->email()['params']['{amount}']);
    }

    #[Test]
    public function it_formats_as_the_admin_set_it_and_real_currencies_stay_as_they_were(): void
    {
        $this->custom(4, 'after', false);
        $this->api('GET', '', self::BUYER);
        $money = $this->app()->getContainer()->make(Currency::class);

        $this->assertSame('1,234.5000₼', $money->format(12345000, 'XCU'));
        $this->assertSame(12345000, $money->toMinor('1234.5', 'XCU'));
        $this->assertSame('1234.5000', $money->toDecimal(12345000, 'XCU'));
        $this->assertSame('12.50 EUR', $money->format(1250, 'EUR'));
        $this->assertSame('1250 JPY', $money->format(1250, 'JPY'));
    }

    #[Test]
    public function it_uses_the_separators_the_admin_chose(): void
    {
        $this->custom(2, 'after', true, 'dot', 'comma');
        $this->api('GET', '', self::BUYER);
        $money = $this->app()->getContainer()->make(Currency::class);

        $this->assertSame('1.234.567,50 ₼', $money->format(123456750, 'XCU'));
        $this->assertSame(123456750, $money->toMinor('1234567.5', 'XCU'), 'Amounts are still typed with a point');
        $this->assertSame('12.50 EUR', $money->format(1250, 'EUR'), 'Real currencies stay as they are');
    }

    #[Test]
    public function four_decimals_with_period_thousands_and_comma_decimals(): void
    {
        $this->custom(4, 'before', true, 'dot', 'comma');
        $this->api('GET', '', self::BUYER);

        $this->assertSame('₼ 1.234,5000', $this->app()->getContainer()->make(Currency::class)->format(12345000, 'XCU'));
    }

    #[Test]
    public function a_space_as_thousands_separator_never_breaks_a_line(): void
    {
        $this->custom(0, 'before', false, 'space', 'dot');
        $this->api('GET', '', self::BUYER);

        $this->assertSame("₼1\u{00A0}234\u{00A0}567", $this->app()->getContainer()->make(Currency::class)->format(1234567, 'XCU'));
    }
}
