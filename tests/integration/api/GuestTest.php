<?php

namespace ErnestDefoe\Kiosk\Tests\integration\api;

use ErnestDefoe\Kiosk\Service\Access;
use ErnestDefoe\Kiosk\Service\Credits;
use ErnestDefoe\Kiosk\Tests\integration\KioskTestCase;
use Flarum\Extend;
use Flarum\User\Guest;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * Guests, and accounts still being created, hold nothing and never make Kiosk throw.
 *
 * fof/anti-spam asks can() about a member while they sign up, before they have an id
 * (Discuss d/40259 #9). Its detectors catch what they throw, so the bug showed as a sign-up
 * whose username was never checked, and as a 500 where nothing caught it.
 */
class GuestTest extends KioskTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-approval', 'flarum-flags', 'fof-anti-spam');
        // A browser carries a CSRF token; a test request as a guest has none.
        $this->extend((new Extend\Csrf())->exemptRoute('users.create')->exemptRoute('posts.create'));
        $this->setting('fof-anti-spam.content-filter.blocked_words', 'spammer');
        $this->setting('fof-anti-spam.content-filter.spam_threshold', 1);
        // One sign-up per address a minute would stop the second one here.
        $this->setting('fof-anti-spam.registrationThrottleSeconds', 0);
        // Guests may reply, so anti-spam checks a guest's post.
        $this->prepareDatabase(['group_permission' => [['group_id' => 2, 'permission' => 'discussion.reply']]]);
    }

    #[Test]
    public function an_account_being_created_holds_nothing(): void
    {
        $this->boot();
        $access = $this->app()->getContainer()->make(Access::class);
        $credits = $this->app()->getContainer()->make(Credits::class);

        $new = new User();
        $new->is_email_confirmed = true;

        foreach ([$new, new Guest()] as $user) {
            $this->assertNull(Access::memberId($user));
            $this->assertFalse($access->has($user, 'tag', self::LOUNGE));
            $this->assertSame([], $access->ids($user, 'post'));
            $this->assertSame([3], $access->permissionGroups($user, [3]));
            $this->assertSame([], $credits->holding($user, 'post', [self::LOUNGE]));
            $this->assertFalse($credits->spend($user, 'post', [self::LOUNGE]));
        }

        $access->forget(null);
    }

    #[Test]
    public function a_social_sign_up_with_a_confirmed_email_is_checked_by_anti_spam(): void
    {
        // A provider's email confirms the account before it is saved: the path Kiosk broke on.
        $this->boot();
        $spam = RegistrationToken::generate('test', 'spam-1', ['email' => 'spam@machine.local'], []);
        $spam->save();

        $response = $this->api('POST', '/users', null, ['type' => 'users', 'attributes' => ['username' => 'spammer', 'token' => $spam->token]]);
        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertFalse($this->db()->table('users')->where('username', 'spammer')->exists());

        $fine = RegistrationToken::generate('test', 'fine-1', ['email' => 'fine@machine.local'], []);
        $fine->save();

        $response = $this->api('POST', '/users', null, ['type' => 'users', 'attributes' => ['username' => 'newcomer', 'token' => $fine->token]]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue((bool) $this->db()->table('users')->where('username', 'newcomer')->value('is_email_confirmed'));
    }

    #[Test]
    public function a_guest_signs_up_and_posts_with_anti_spam_installed(): void
    {
        $response = $this->api('POST', '/users', null, ['type' => 'users', 'attributes' => ['username' => 'spammer', 'email' => 's@machine.local', 'password' => 'too-obscure']]);
        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());

        $response = $this->api('POST', '/users', null, ['type' => 'users', 'attributes' => ['username' => 'visitor', 'email' => 'v@machine.local', 'password' => 'too-obscure']]);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        // A guest's reply is judged by anti-spam and by Kiosk's reply policy; neither throws.
        $response = $this->api('POST', '/posts', null, [
            'type' => 'posts',
            'attributes' => ['content' => 'Call me on +1 202 555 0143'],
            'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
        ]);
        $this->assertLessThan(500, $response->getStatusCode(), (string) $response->getBody());
    }
}
