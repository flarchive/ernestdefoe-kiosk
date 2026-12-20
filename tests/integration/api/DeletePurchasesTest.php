<?php

namespace ErnestDefoe\Kiosk\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Kiosk\Tests\integration\KioskTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Admin › Purchases: unfinished (awaiting a transfer, expired, long-abandoned)
 * and refunded purchases can be deleted, one or many at a time. Anything paid
 * and not refunded never can, whatever ids are sent.
 */
class DeletePurchasesTest extends KioskTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setting('ernestdefoe-kiosk.bank_enabled', '1');
        $this->setting('ernestdefoe-kiosk.bank_details', "Example Forum Ltd\nIBAN XX00 TEST 0000");
    }

    private function gold(array $extra = []): array
    {
        return $this->product([['type' => 'group', 'targetId' => self::GOLD]], [['kind' => 'one_off', 'amount' => '12.50', 'currency' => 'EUR']], $extra);
    }

    /** @return array{id: int, number: string} an order waiting for a bank transfer */
    private function order(array $product, array $options = []): array
    {
        $response = $this->api('POST', '/kiosk/checkout', self::BUYER, ['priceId' => $product['prices'][0]['id'], 'provider' => 'bank'] + $options);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $number = $this->json($response)['data']['number'];

        return ['id' => (int) $this->db()->table('kiosk_purchases')->where('number', $number)->value('id'), 'number' => $number];
    }

    /** @return int[] */
    private function delete(array $ids, int $as = 1): array
    {
        $response = $this->api('POST', '/kiosk/admin/purchases/delete', $as, ['ids' => $ids]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['data']['deleted'];
    }

    private function exists(int $id): bool
    {
        return $this->db()->table('kiosk_purchases')->where('id', $id)->exists();
    }

    #[Test]
    public function only_an_admin_can_delete(): void
    {
        $order = $this->order($this->gold());

        foreach ([self::BUYER, self::STAFF] as $who) {
            $this->assertSame(403, $this->api('POST', '/kiosk/admin/purchases/delete', $who, ['ids' => [$order['id']]])->getStatusCode());
        }
        // A guest (no session, so the CSRF check answers first).
        $this->assertContains($this->api('POST', '/kiosk/admin/purchases/delete', null, ['ids' => [$order['id']]])->getStatusCode(), [400, 401, 403]);
        $this->assertTrue($this->exists($order['id']));
    }

    #[Test]
    public function an_unpaid_transfer_is_deleted_and_gives_back_its_stock_coupon_and_notification(): void
    {
        $product = $this->gold(['stock' => 1]);
        $this->api('POST', '/kiosk/admin/coupons', 1, ['code' => 'TENOFF', 'kind' => 'percent', 'value' => 10, 'maxUses' => 1]);
        $order = $this->order($product, ['coupon' => 'TENOFF']);
        $this->assertSame(1, (int) $this->db()->table('kiosk_products')->value('reserved_count'));
        $this->assertSame(1, (int) $this->db()->table('kiosk_coupons')->value('used_count'));
        $this->assertSame(1, $this->db()->table('notifications')->where('type', 'kioskPurchase')->count());

        // The admin list offers it.
        $row = $this->json($this->api('GET', '/kiosk/admin/purchases', 1))['data'][0];
        $this->assertTrue($row['canDelete']);

        $this->assertSame([$order['id']], $this->delete([$order['id']]));

        $this->assertFalse($this->exists($order['id']));
        $this->assertSame(0, (int) $this->db()->table('kiosk_products')->value('reserved_count'));
        $this->assertSame(0, (int) $this->db()->table('kiosk_coupons')->value('used_count'));
        // No notification left pointing at a purchase that's gone, and the buyer wasn't told it was "canceled".
        $this->assertSame(0, $this->db()->table('notifications')->where('type', 'kioskPurchase')->count());
        $this->assertSame(200, $this->api('GET', '/notifications', self::BUYER)->getStatusCode());
    }

    #[Test]
    public function a_paid_purchase_is_never_deleted_but_a_refunded_one_is(): void
    {
        $paid = $this->order($this->gold());
        $this->assertSame(204, $this->api('POST', '/kiosk/transfers/'.$paid['number'].'/paid', 1)->getStatusCode());

        $row = $this->json($this->api('GET', '/kiosk/admin/purchases', 1))['data'][0];
        $this->assertSame('active', $row['status']);
        $this->assertFalse($row['canDelete']);

        // Sent anyway, alone or in a batch: refused, and nothing about it changes.
        $waiting = $this->order($this->gold());
        $this->assertSame([$waiting['id']], $this->delete([$paid['id'], $waiting['id'], 999999]));
        $this->assertTrue($this->exists($paid['id']));
        $this->assertSame('active', $this->db()->table('kiosk_purchases')->where('id', $paid['id'])->value('status'));
        $this->assertSame(1, $this->db()->table('kiosk_payments')->where('purchase_id', $paid['id'])->count());

        // Ended (paid, then over) is still paid: kept.
        $this->assertSame(200, $this->api('POST', '/kiosk/admin/purchases/'.$paid['id'].'/end', 1)->getStatusCode());
        $this->assertSame([], $this->delete([$paid['id']]));

        // Refunded: deleted with its payments and entitlements.
        $this->db()->table('kiosk_purchases')->where('id', $paid['id'])->update(['status' => 'refunded']);
        $this->assertSame([$paid['id']], $this->delete([$paid['id']]));
        $this->assertFalse($this->exists($paid['id']));
        $this->assertSame(0, $this->db()->table('kiosk_payments')->where('purchase_id', $paid['id'])->count());
        $this->assertSame(0, $this->db()->table('kiosk_entitlements')->where('purchase_id', $paid['id'])->count());
    }

    #[Test]
    public function a_pending_checkout_waits_until_no_payment_can_still_arrive(): void
    {
        $order = $this->order($this->gold());
        $this->db()->table('kiosk_purchases')->where('id', $order['id'])->update(['status' => 'pending', 'provider' => 'paypal', 'created_at' => Carbon::now()->subHour()]);

        // A PayPal approval could still land on it.
        $this->assertSame([], $this->delete([$order['id']]));
        $this->assertTrue($this->exists($order['id']));

        $this->db()->table('kiosk_purchases')->where('id', $order['id'])->update(['created_at' => Carbon::now()->subDays(3)]);
        $this->assertSame([$order['id']], $this->delete([$order['id']]));
        $this->assertFalse($this->exists($order['id']));
    }

    #[Test]
    public function many_at_once_in_one_request(): void
    {
        $ids = [];
        foreach (range(1, 3) as $i) {
            $ids[] = $this->order($this->gold())['id'];
        }
        // Expired ones (a cancelled transfer) go too.
        $this->db()->table('kiosk_purchases')->where('id', $ids[0])->update(['status' => 'expired']);

        $this->assertEqualsCanonicalizing($ids, $this->delete([...$ids, $ids[1], 'x', -4]));
        $this->assertSame(0, $this->db()->table('kiosk_purchases')->count());
    }
}
