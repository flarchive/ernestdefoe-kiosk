<?php

namespace ErnestDefoe\Kiosk\Tests\integration\api;

use ErnestDefoe\Kiosk\Extend\MeteredPosting;
use ErnestDefoe\Kiosk\Service\Credits;
use ErnestDefoe\Kiosk\Tests\integration\KioskTestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/** Another extension meters posting in the Lounge: Kiosk neither locks it nor spends there. */
class MeteredPostingTest extends KioskTestCase
{
    protected function setUp(): void
    {
        $this->extend(new MeteredPosting(MeteredLounge::class));

        parent::setUp();
    }

    private function start(int $user, string $title): int
    {
        $this->db()->table('posts')->where('user_id', $user)->update(['created_at' => '2020-01-01 00:00:00']);

        return $this->api('POST', '/discussions', $user, [
            'type' => 'discussions',
            'attributes' => ['title' => $title, 'content' => 'Hello there, this is a listing.'],
            'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => (string) self::LOUNGE]]]],
        ])->getStatusCode();
    }

    #[Test]
    public function a_metered_tag_is_not_locked_and_its_credits_are_left_to_the_meter(): void
    {
        $listing = $this->product([['type' => 'post', 'targetId' => self::LOUNGE]], [['kind' => 'one_off', 'amount' => '3.00', 'currency' => 'USD']]);

        $this->assertSame([], $this->json($this->api('GET', '/', self::BUYER))['data']['attributes']['kioskPostTags'], 'Not locked');
        $this->assertSame(201, $this->start(self::BUYER, 'Free one'), 'No credit needed');

        $this->assertSame(201, $this->api('POST', '/kiosk/admin/grants', 1, ['user' => 'buyer', 'productId' => $listing['id'], 'days' => 0])->getStatusCode());
        $this->assertSame(201, $this->start(self::BUYER, 'Still free'));

        $credits = $this->app()->getContainer()->make(Credits::class);
        $buyer = User::query()->findOrFail(self::BUYER);
        $this->assertSame([self::LOUNGE => ['credits' => 1, 'pass' => false]], $credits->holding($buyer, 'post', [1, self::LOUNGE]), 'Kiosk did not spend it');
        $this->assertTrue($credits->spend($buyer, 'post', [self::LOUNGE]));
        $this->assertSame([], $credits->holding($buyer, 'post', [self::LOUNGE]));
    }
}

class MeteredLounge
{
    /** @return list<int> */
    public function __invoke(): array
    {
        return [2];
    }
}
