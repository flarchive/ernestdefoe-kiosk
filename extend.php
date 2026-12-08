<?php

/*
 * Kiosk — sell anything on a Flarum forum.
 *
 * The shape of it: the admin makes PRODUCTS, each unlocking one or more items
 * (a group, a tag, or anything another extension registers as an unlock type)
 * at one or more PRICES. Buying makes a PURCHASE, paying for it makes
 * ENTITLEMENTS, and every gate asks Access whether the member holds an item
 * right now. Providers (PayPal now) only move money and report back; the
 * ledger here is the record.
 */

use ErnestDefoe\Kiosk\Api;
use ErnestDefoe\Kiosk\Console\SweepCommand;
use ErnestDefoe\Kiosk\Content;
use ErnestDefoe\Kiosk\Extend as Kiosk;
use ErnestDefoe\Kiosk\KioskServiceProvider;
use ErnestDefoe\Kiosk\Listener\HideSecrets;
use ErnestDefoe\Kiosk\Notification\PurchaseBlueprint;
use ErnestDefoe\Kiosk\Provider\PayPal;
use ErnestDefoe\Kiosk\Provider\Stripe;
use ErnestDefoe\Kiosk\Service\Access;
use ErnestDefoe\Kiosk\Service\PaidTags;
use ErnestDefoe\Kiosk\Unlock\GroupUnlock;
use ErnestDefoe\Kiosk\Unlock\TagUnlock;
use Flarum\Api\Context;
use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Settings\Event\Deserializing;
use Flarum\User\User;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        // The store, return and purchases pages are their own chunks.
        ->jsDirectory(__DIR__.'/js/dist/forum')
        ->css(__DIR__.'/less/forum.less')
        ->route('/store', 'kiosk.store')
        ->route('/store/purchases', 'kiosk.purchases')
        ->route('/store/selling', 'kiosk.selling')
        ->route('/store/return/{number:K-[A-Za-z0-9]{10}}', 'kiosk.return'),

    // 🚨 No jsDirectory for the admin: it has no lazy chunks, and Flarum creates
    // a missing chunk folder inside vendor, which fails where vendor isn't
    // writable (as it shouldn't be). ShippedAssetsTest guards this.
    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/less/admin.less'),

    new Extend\Locales(__DIR__.'/locale'),

    (new Extend\View())->namespace('ernestdefoe-kiosk', __DIR__.'/views'),

    (new Extend\ServiceProvider())->register(KioskServiceProvider::class),

    new Kiosk\UnlockType('group', GroupUnlock::class),
    new Kiosk\UnlockType('discussion', \ErnestDefoe\Kiosk\Unlock\DiscussionUnlock::class),
    // "No ads", for any product to include. See Service\Ads.
    new Kiosk\UnlockType('ads', \ErnestDefoe\Kiosk\Unlock\AdFreeUnlock::class),

    // The admin's ads: the ones this visitor may see ride in the forum
    // payload (cached; no query), so a page never waits on a second request.
    (new Extend\ApiResource(ForumResource::class))
        ->fields(fn () => [
            // The "Selling" link in the store and on the profile: a member allowed to sell.
            Schema\Boolean::make('kioskCanSell')
                ->get(fn ($forum, \Flarum\Api\Context $context) => resolve(\ErnestDefoe\Kiosk\Seller\Sellers::class)->maySell($context->getActor())),
            // The forum's own currency, for js/src/common/money.ts (null when none): one small object.
            Schema\Arr::make('kioskCustomCurrency')
                ->nullable()
                ->get(fn () => resolve(\ErnestDefoe\Kiosk\Service\Currency::class)->custom()),
            Schema\Arr::make('kioskAds')
                ->get(fn ($forum, Context $context) => resolve(\ErnestDefoe\Kiosk\Service\Ads::class)->forActor($context->getActor())),
            Schema\Str::make('kioskAdFreeProduct')
                ->nullable()
                ->get(fn ($forum, Context $context) => resolve(\ErnestDefoe\Kiosk\Service\Ads::class)->offer($context->getActor())),
        ]),

    (new Extend\Event())->listen(\Flarum\Discussion\Event\Started::class, \ErnestDefoe\Kiosk\Listener\SpendPostingCredit::class),

    // Paid discussions (in a teaser tag, or sold one by one): replies are left
    // out of every post query, the first post renders as a faded excerpt, and
    // replying takes having bought it. See Service\Gate.
    (new Extend\ModelVisibility(\Flarum\Post\Post::class))->scope(\ErnestDefoe\Kiosk\Access\ScopePostVisibility::class),
    (new Extend\Formatter())->render(\ErnestDefoe\Kiosk\Formatter\TeaseContent::class),
    (new Extend\Policy())->modelPolicy(\Flarum\Discussion\Discussion::class, \ErnestDefoe\Kiosk\Access\DiscussionPolicy::class),
    (new Extend\ApiResource(\Flarum\Api\Resource\PostResource::class))
        // 🚨 A page of posts from many discussions: their tags in one query.
        ->endpoint('index', fn ($endpoint) => $endpoint->beforeSerialization(fn (Context $context, array $results) => resolve(\ErnestDefoe\Kiosk\Service\Gate::class)->prime($results['models'], 'discussion_id')))
        ->fields(fn () => [
            Schema\Boolean::make('kioskLocked')
                ->get(fn ($post, Context $context) => (int) $post->number === 1 && $post->discussion_id
                    && resolve(\ErnestDefoe\Kiosk\Service\Gate::class)->isLocked($context->getActor(), (int) $post->discussion_id, $post->user_id ? (int) $post->user_id : null)),
        ]),
    (new Extend\ApiResource(\Flarum\Api\Resource\DiscussionResource::class))
        ->endpoint('index', fn ($endpoint) => $endpoint->before(function (Context $context): void {
            if (trim((string) ($context->request->getQueryParams()['filter']['q'] ?? '')) !== '') {
                resolve(\ErnestDefoe\Kiosk\Service\Gate::class)->searching = true;
            }
        })->after(function (Context $context, mixed $data) {
            resolve(\ErnestDefoe\Kiosk\Service\Gate::class)->searching = false;

            return $data;
        }))
        ->endpoint('index', fn ($endpoint) => $endpoint->beforeSerialization(fn (Context $context, array $results) => resolve(\ErnestDefoe\Kiosk\Service\Gate::class)->prime($results['models'], 'id')))
        ->fields(fn () => [
            Schema\Boolean::make('kioskLocked')
                // Lists load tags already: the gate uses them, saving a lookup per row.
                ->get(fn ($discussion, Context $context) => resolve(\ErnestDefoe\Kiosk\Service\Gate::class)->isDiscussionLocked($context->getActor(), $discussion)),
            // The author's bump credits for it. Only asked of the author's own
            // discussions, from what they hold (no query).
            Schema\Integer::make('kioskBumps')
                ->visible(fn ($discussion, Context $context) => ! $context->getActor()->isGuest() && (int) $discussion->user_id === (int) $context->getActor()->id)
                ->get(function ($discussion, Context $context) {
                    $credits = resolve(\ErnestDefoe\Kiosk\Service\Credits::class);
                    if (! $credits->tags()['bump']) {
                        return 0;
                    }
                    $tags = $discussion->relationLoaded('tags')
                        ? $discussion->tags->pluck('id')->map(fn ($v) => (int) $v)->all()
                        : resolve(\ErnestDefoe\Kiosk\Service\Gate::class)->tagsOf((int) $discussion->id);

                    return $credits->bumpsFor($context->getActor(), $tags);
                }),
        ]),
    new Kiosk\Provider('paypal', PayPal::class),
    new Kiosk\Provider('stripe', Stripe::class),
    new Kiosk\Provider('btcpay', \ErnestDefoe\Kiosk\Provider\BTCPay::class),
    new Kiosk\Provider('nowpayments', \ErnestDefoe\Kiosk\Provider\NOWPayments::class),
    // Manual bank transfer: the order waits until someone sees the money arrive.
    new Kiosk\Provider('bank', \ErnestDefoe\Kiosk\Provider\Bank::class),

    // Buyers' proofs of payment: under storage/, never served from the web root.
    (new Extend\Filesystem())->disk('ernestdefoe-kiosk-proofs', fn (\Flarum\Foundation\Paths $paths) => ['root' => $paths->storage.'/kiosk/proofs']),

    (new Extend\Conditional())->whenExtensionEnabled('flarum-tags', fn () => [
        new Kiosk\UnlockType('tag', TagUnlock::class),
        (new Extend\Event())->listen(\Flarum\Tags\Event\DiscussionWasTagged::class, \ErnestDefoe\Kiosk\Listener\SpendCreditOnRetag::class),
        // Paid actions in a tag: posting (credits or a pass), bumping, tipping.
        new Kiosk\UnlockType('post', \ErnestDefoe\Kiosk\Unlock\PostInTagUnlock::class),
        new Kiosk\UnlockType('bump', \ErnestDefoe\Kiosk\Unlock\BumpUnlock::class),
        new Kiosk\UnlockType('tip', \ErnestDefoe\Kiosk\Unlock\TipUnlock::class),
        (new Extend\Policy())->modelPolicy(\Flarum\Tags\Tag::class, \ErnestDefoe\Kiosk\Access\TagPolicy::class),

        // A shared link to a paid tag shows how to join instead of "not found".
        (new Extend\Frontend('forum'))
            ->removeRoute('tag')
            ->route('/t/{slug}', 'tag', Content\LockedTag::class),

        // Paid tags this visitor can't see, shown locked with a Buy button.
        (new Extend\ApiResource(ForumResource::class))
            ->fields(fn () => [
                Schema\Arr::make('kioskLockedTags')
                    ->get(fn ($forum, Context $context) => resolve(PaidTags::class)->lockedFor($context->getActor())),
                // Tags where posting is paid and this visitor can't post yet; and where
                // bumps and tips are sold. Cached lists and Access: no query.
                Schema\Arr::make('kioskPostTags')
                    ->get(fn ($forum, Context $context) => resolve(\ErnestDefoe\Kiosk\Service\Credits::class)->postLockedTags($context->getActor())),
                Schema\Arr::make('kioskTipTags')
                    ->get(fn () => resolve(\ErnestDefoe\Kiosk\Service\Credits::class)->tags()['tip']),
            ]),
    ]),

    // A buyer's permissions include what they hold; a lapsed member's do not,
    // from the second it lapses. See Access::permissionGroups.
    (new Extend\User())->permissionGroups(fn (User $user, array $groupIds) => resolve(Access::class)->permissionGroups($user, $groupIds)),

    (new Extend\Routes('api'))
        ->get('/kiosk/store', 'kiosk.store', Api\StoreController::class)
        ->post('/kiosk/checkout', 'kiosk.checkout', Api\CheckoutController::class)
        ->get('/kiosk/purchases', 'kiosk.purchases.index', Api\PurchaseController::class)
        ->get('/kiosk/purchases/{number}', 'kiosk.purchases.show', Api\PurchaseController::class)
        ->post('/kiosk/purchases/{number}/confirm', 'kiosk.purchases.confirm', Api\PurchaseController::class)
        ->post('/kiosk/purchases/{number}/cancel', 'kiosk.purchases.cancel', Api\PurchaseController::class)
        ->post('/kiosk/purchases/{number}/switch', 'kiosk.purchases.switch', Api\PurchaseController::class)
        ->post('/kiosk/purchases/{number}/seats', 'kiosk.purchases.seats.add', Api\PurchaseController::class)
        ->delete('/kiosk/purchases/{number}/seats/{userId:[0-9]+}', 'kiosk.purchases.seats.remove', Api\PurchaseController::class)
        // Bank transfers: the admin's queue, Mark paid, Cancel, and the buyer's proof.
        ->get('/kiosk/admin/transfers', 'kiosk.admin.transfers', Api\Admin\TransfersController::class)
        ->post('/kiosk/transfers/{number}/paid', 'kiosk.transfers.paid', Api\Transfer\MarkPaidController::class)
        ->post('/kiosk/transfers/{number}/cancel', 'kiosk.transfers.cancel', Api\Transfer\CancelController::class)
        ->post('/kiosk/transfers/{number}/proof', 'kiosk.transfers.proof.upload', Api\Transfer\UploadProofController::class)
        ->get('/kiosk/transfers/{number}/proof', 'kiosk.transfers.proof', Api\Transfer\ShowProofController::class)
        ->post('/kiosk/coupons/check', 'kiosk.coupons.check', Api\CouponController::class)
        ->post('/kiosk/webhooks/{provider:[a-z]+}', 'kiosk.webhooks', Api\WebhookController::class)
        ->post('/kiosk/webhooks/{provider:[a-z]+}/{account:[0-9]+}', 'kiosk.webhooks.seller', Api\WebhookController::class)
        ->post('/kiosk/discussions/{id:[0-9]+}/bump', 'kiosk.discussions.bump', Api\ActionsController::class)
        ->get('/kiosk/discussions/{id:[0-9]+}/tips', 'kiosk.discussions.tips', Api\ActionsController::class)
        ->get('/kiosk/admin/overview', 'kiosk.admin.overview', Api\Admin\OverviewController::class)
        ->get('/kiosk/admin/products', 'kiosk.admin.products', Api\Admin\ProductsController::class)
        ->post('/kiosk/admin/products', 'kiosk.admin.products.create', Api\Admin\ProductsController::class)
        ->post('/kiosk/admin/products/order', 'kiosk.admin.products.order', Api\Admin\ProductsController::class)
        ->patch('/kiosk/admin/products/{id:[0-9]+}', 'kiosk.admin.products.update', Api\Admin\ProductsController::class)
        ->delete('/kiosk/admin/products/{id:[0-9]+}', 'kiosk.admin.products.delete', Api\Admin\ProductsController::class)
        ->get('/kiosk/admin/unlocks', 'kiosk.admin.unlocks', Api\Admin\UnlocksController::class)
        ->get('/kiosk/admin/purchases', 'kiosk.admin.purchases', Api\Admin\PurchasesController::class)
        ->post('/kiosk/admin/purchases/{id:[0-9]+}/cancel', 'kiosk.admin.purchases.cancel', Api\Admin\PurchasesController::class)
        ->post('/kiosk/admin/purchases/{id:[0-9]+}/end', 'kiosk.admin.purchases.end', Api\Admin\PurchasesController::class)
        ->post('/kiosk/admin/purchases/{id:[0-9]+}/refund', 'kiosk.admin.purchases.refund', Api\Admin\PurchasesController::class)
        ->post('/kiosk/admin/purchases/delete', 'kiosk.admin.purchases.delete', Api\Admin\PurchasesController::class)
        ->post('/kiosk/admin/grants', 'kiosk.admin.grants', Api\Admin\PurchasesController::class)
        ->get('/kiosk/admin/webhooks', 'kiosk.admin.webhooks', Api\Admin\WebhooksController::class)
        ->post('/kiosk/admin/webhooks/{id:[0-9]+}/replay', 'kiosk.admin.webhooks.replay', Api\Admin\WebhooksController::class)
        ->get('/kiosk/admin/ads', 'kiosk.admin.ads', Api\Admin\AdsController::class)
        ->post('/kiosk/admin/ads', 'kiosk.admin.ads.create', Api\Admin\AdsController::class)
        ->patch('/kiosk/admin/ads/{id:[0-9]+}', 'kiosk.admin.ads.update', Api\Admin\AdsController::class)
        ->delete('/kiosk/admin/ads/{id:[0-9]+}', 'kiosk.admin.ads.delete', Api\Admin\AdsController::class)
        ->post('/kiosk/admin/ads/{id:[0-9]+}/image', 'kiosk.admin.ads.image', Api\Admin\AdsController::class)
        ->post('/kiosk/ads/seen', 'kiosk.ads.seen', Api\AdsController::class)
        ->post('/kiosk/ads/{id:[0-9]+}/click', 'kiosk.ads.click', Api\AdsController::class)
        ->get('/kiosk/admin/coupons', 'kiosk.admin.coupons', Api\Admin\CouponsController::class)
        ->post('/kiosk/admin/coupons', 'kiosk.admin.coupons.create', Api\Admin\CouponsController::class)
        ->delete('/kiosk/admin/coupons/{id:[0-9]+}', 'kiosk.admin.coupons.delete', Api\Admin\CouponsController::class)
        ->post('/kiosk/admin/paypal', 'kiosk.admin.paypal', Api\Admin\PayPalController::class)
        ->post('/kiosk/admin/stripe', 'kiosk.admin.stripe', Api\Admin\StripeController::class)
        ->post('/kiosk/admin/btcpay', 'kiosk.admin.btcpay', Api\Admin\CryptoController::class)
        ->post('/kiosk/admin/btcpay/disconnect', 'kiosk.admin.btcpay.disconnect', Api\Admin\CryptoController::class)
        ->post('/kiosk/admin/nowpayments', 'kiosk.admin.nowpayments', Api\Admin\CryptoController::class)
        ->post('/kiosk/admin/nowpayments/disconnect', 'kiosk.admin.nowpayments.disconnect', Api\Admin\CryptoController::class)
        ->post('/kiosk/btcpay/authorized', 'kiosk.btcpay.authorized', Api\Admin\CryptoController::class)
        // A member's Selling page (members' own listings, accounts and sales).
        ->get('/kiosk/selling', 'kiosk.selling.show', Api\SellingController::class)
        ->get('/kiosk/selling/items', 'kiosk.selling.items', Api\SellingController::class)
        ->post('/kiosk/selling/terms', 'kiosk.selling.terms', Api\SellingController::class)
        ->post('/kiosk/selling/accounts/{provider:[a-z]+}', 'kiosk.selling.accounts.connect', Api\SellingController::class)
        ->delete('/kiosk/selling/accounts/{provider:[a-z]+}', 'kiosk.selling.accounts.remove', Api\SellingController::class)
        ->get('/kiosk/selling/stripe/{account:[0-9]+}', 'kiosk.selling.stripe', Api\SellingController::class)
        ->post('/kiosk/selling/btcpay/{account:[0-9]+}', 'kiosk.selling.btcpay', Api\SellingController::class)
        ->post('/kiosk/selling/listings', 'kiosk.selling.listings.save', Api\SellingController::class)
        ->post('/kiosk/selling/listings/{id:[0-9]+}', 'kiosk.selling.listings.save.id', Api\SellingController::class)
        ->delete('/kiosk/selling/listings/{id:[0-9]+}', 'kiosk.selling.listings.delete', Api\SellingController::class)
        ->post('/kiosk/selling/sales/{number}/refund', 'kiosk.selling.sales.refund', Api\SellingController::class)
        // Members' listings waiting for a moderator.
        ->get('/kiosk/admin/listings', 'kiosk.admin.listings', Api\Admin\ListingsController::class)
        ->post('/kiosk/admin/listings/{id:[0-9]+}', 'kiosk.admin.listings.review', Api\Admin\ListingsController::class),

    // Providers cannot send a CSRF token; the signature check stands in for it.
    (new Extend\Csrf())->exemptRoute('kiosk.webhooks')->exemptRoute('kiosk.webhooks.seller')->exemptRoute('kiosk.btcpay.authorized')->exemptRoute('kiosk.selling.btcpay'),

    new Extend\ApiResource(Api\Resource\PurchaseResource::class),

    (new Extend\Notification())->type(PurchaseBlueprint::class, ['alert', 'email'])
        ->beforeSending(\ErnestDefoe\Kiosk\Listener\WithholdPaidPosts::class),

    (new Extend\Event())->listen(Deserializing::class, HideSecrets::class),
    (new Extend\Event())->listen(\Flarum\Settings\Event\Saving::class, \ErnestDefoe\Kiosk\Listener\ValidateCustomCurrency::class),

    (new Extend\Console())
        ->command(SweepCommand::class)
        ->command(\ErnestDefoe\Kiosk\Console\ImportFloxumCommand::class)
        ->schedule(SweepCommand::class, function (\Illuminate\Console\Scheduling\Event $event): void {
            $event->everyTenMinutes()->withoutOverlapping();
        }),

    // A seller's refund and support terms, shown on their listings.
    (new Extend\User())->registerPreference('kioskSellerTerms', fn ($value) => mb_substr((string) $value, 0, 2000), ''),

    (new Extend\Settings())
        ->default('ernestdefoe-kiosk.grace_days', 3)
        // The forum's own currency (blank code: off). See Service\Currency.
        ->default('ernestdefoe-kiosk.custom_currency_code', '')
        ->default('ernestdefoe-kiosk.custom_currency_symbol', '')
        ->default('ernestdefoe-kiosk.custom_currency_name', '')
        ->default('ernestdefoe-kiosk.custom_currency_decimals', 2)
        ->default('ernestdefoe-kiosk.custom_currency_position', 'before')
        ->default('ernestdefoe-kiosk.custom_currency_space', false)
        ->default('ernestdefoe-kiosk.custom_currency_thousands', 'comma')
        ->default('ernestdefoe-kiosk.custom_currency_decimal', 'dot')
        // Bank transfer (never sent to the forum: the details reach only an order's buyer).
        ->default('ernestdefoe-kiosk.bank_enabled', false)
        ->default('ernestdefoe-kiosk.bank_reference', '{number}')
        ->default('ernestdefoe-kiosk.bank_expiry_days', 7)
        ->default('ernestdefoe-kiosk.sellers', false)
        ->default('ernestdefoe-kiosk.seller_fee_percent', 0)
        ->serializeToForum('kioskSellers', 'ernestdefoe-kiosk.sellers', 'boolval')
        ->default('ernestdefoe-kiosk.show_nav', true)
        ->default('ernestdefoe-kiosk.ads_every_posts', 5)
        ->default('ernestdefoe-kiosk.ads_every_discussions', 10)
        ->default('ernestdefoe-kiosk.ads_label', true)
        ->serializeToForum('kioskShowNav', 'ernestdefoe-kiosk.show_nav', 'boolval')
        ->serializeToForum('kioskAdsEveryPosts', 'ernestdefoe-kiosk.ads_every_posts', 'intval')
        ->serializeToForum('kioskAdsEveryDiscussions', 'ernestdefoe-kiosk.ads_every_discussions', 'intval')
        ->serializeToForum('kioskAdsLabel', 'ernestdefoe-kiosk.ads_label', 'boolval'),

    // Listeners written for the old Ernestdefoe\Kiosk\ spelling (before 1.5.2) still hear each event once.
    (new \Flarum\Extend\Event())
        ->listen(\ErnestDefoe\Kiosk\Event\PurchaseActivated::class, \ErnestDefoe\Kiosk\Listener\OldEventNames::class)
        ->listen(\ErnestDefoe\Kiosk\Event\PurchaseCanceled::class, \ErnestDefoe\Kiosk\Listener\OldEventNames::class)
        ->listen(\ErnestDefoe\Kiosk\Event\PurchaseEnded::class, \ErnestDefoe\Kiosk\Listener\OldEventNames::class)
        ->listen(\ErnestDefoe\Kiosk\Event\PurchaseRenewed::class, \ErnestDefoe\Kiosk\Listener\OldEventNames::class),
];
