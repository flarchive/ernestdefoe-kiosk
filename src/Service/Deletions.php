<?php

namespace ErnestDefoe\Kiosk\Service;

use Carbon\Carbon;
use ErnestDefoe\Kiosk\Model\Coupon;
use ErnestDefoe\Kiosk\Model\Entitlement;
use ErnestDefoe\Kiosk\Model\Payment;
use ErnestDefoe\Kiosk\Model\Purchase;
use ErnestDefoe\Kiosk\Notification\PurchaseBlueprint;
use Flarum\Notification\Notification;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * Admins clearing out purchases that never became a sale: unfinished ones
 * (an unpaid bank transfer, an expired or long-abandoned checkout) and
 * refunded ones. Anything paid and not refunded can never be deleted.
 */
class Deletions
{
    /**
     * A checkout still pending this long can't be paid any more (crypto, the
     * slowest, gets two days): before then a late payment could still arrive.
     */
    private const PENDING_HOURS = 48;

    /** Most rows one request may delete. */
    public const MAX = 200;

    public function __construct(
        private Transfers $transfers,
        private ConnectionInterface $db,
        private LoggerInterface $log,
    ) {
    }

    public static function deletable(Purchase $purchase): bool
    {
        return match ($purchase->status) {
            Purchase::AWAITING, Purchase::EXPIRED, Purchase::REFUNDED => true,
            Purchase::PENDING => $purchase->created_at !== null && $purchase->created_at->lt(Carbon::now()->subHours(self::PENDING_HOURS)),
            default => false,
        };
    }

    /**
     * @param int[] $ids
     * @return int[] the ids really deleted; the rest weren't deletable (or are gone)
     */
    public function delete(array $ids, User $by): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0))), 0, self::MAX);
        if (! $ids) {
            return [];
        }

        $deleted = [];
        foreach (Purchase::query()->whereIn('id', $ids)->with('user')->get() as $purchase) {
            if (! self::deletable($purchase) || ! $this->settle($purchase)) {
                continue;
            }

            $gone = $this->db->transaction(function () use ($purchase) {
                // 🚨 The status in the WHERE: a payment marked in the meantime keeps its row.
                if (! Purchase::query()->whereKey($purchase->id)->whereIn('status', [Purchase::EXPIRED, Purchase::REFUNDED])->exists()) {
                    return false;
                }
                Payment::query()->where('purchase_id', $purchase->id)->delete();
                Entitlement::query()->where('purchase_id', $purchase->id)->delete();
                $this->db->table('kiosk_seats')->where('purchase_id', $purchase->id)->delete();
                Notification::query()->where('type', PurchaseBlueprint::getType())->where('subject_id', $purchase->id)->delete();

                return (bool) Purchase::query()->whereKey($purchase->id)->whereIn('status', [Purchase::EXPIRED, Purchase::REFUNDED])->delete();
            });

            if ($gone) {
                $this->transfers->dropProof($purchase);
                $deleted[] = (int) $purchase->id;
                $this->log->info(sprintf(
                    '[kiosk] %s (#%d) deleted purchase %s: %s, %s %d %s, member %s (#%d)',
                    $by->username, $by->id, $purchase->number, $purchase->product_name, $purchase->status === Purchase::REFUNDED ? 'refunded' : 'unfinished',
                    $purchase->amount_cents, $purchase->currency, $purchase->user->username ?? '?', $purchase->user_id
                ));
            }
        }

        return $deleted;
    }

    /** An unfinished order is called off first, so its stock and coupon use go back. */
    private function settle(Purchase $purchase): bool
    {
        if ($purchase->status === Purchase::AWAITING) {
            return $this->transfers->discard($purchase);
        }

        if ($purchase->status === Purchase::PENDING) {
            if (! Purchase::query()->whereKey($purchase->id)->where('status', Purchase::PENDING)->update(['status' => Purchase::EXPIRED, 'updated_at' => Carbon::now()])) {
                return false;
            }
            Coupon::release($purchase->coupon_code);
            $purchase->status = Purchase::EXPIRED;
        }

        return true;
    }
}
