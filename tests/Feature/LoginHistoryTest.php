<?php

namespace Tests\Feature;

use App\Events\LoginsEnded;
use App\Livewire\Profile\Panel;
use App\Models\LoginRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class LoginHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0 Safari/537.36';

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->me = $this->user('me@example.com');
    }

    private function user(string $email): User
    {
        return User::create(['name' => 'Me', 'email' => $email, 'password' => 'password', 'is_admin' => false, 'account_status' => 'active'])->fresh();
    }

    private function signIn(array $extra = [])
    {
        $this->post('/login', ['email' => 'me@example.com', 'password' => 'password'] + $extra)->assertRedirect('/chat');

        return $this->get('/chat', ['User-Agent' => self::CHROME])->assertOk();
    }

    /** Another device of the same person. */
    private function otherDevice(array $extra = []): LoginRecord
    {
        return LoginRecord::create($extra + ['user_id' => $this->me->id, 'user_agent' => 'Firefox', 'last_active_at' => now()]);
    }

    /** What a new device does: no session and no cookies of the old one. */
    private function forgetBrowser(): void
    {
        $this->flushSession();
        Auth::forgetGuards();
        $this->defaultCookies = [];
    }

    public function test_signing_in_makes_one_record_with_device_and_time(): void
    {
        $this->signIn();
        $this->get('/chat');

        $login = LoginRecord::sole();
        $this->assertSame($this->me->id, $login->user_id);
        $this->assertSame('Chrome on Windows', $login->device());
        $this->assertSame('127.0.0.1', $login->ip_address);
        $this->assertNull($login->ended_at);
    }

    public function test_a_wrong_password_makes_no_record(): void
    {
        $this->post('/login', ['email' => 'me@example.com', 'password' => 'wrong']);
        $this->get('/chat')->assertRedirect('/login');

        $this->assertSame(0, LoginRecord::count());
    }

    public function test_last_active_moves_on_but_not_on_every_request(): void
    {
        $this->freezeSecond();
        $this->signIn();
        $start = LoginRecord::sole()->last_active_at;

        $this->travel(30)->seconds();
        $this->postJson('/presence/ping')->assertOk();
        $this->assertEquals($start, LoginRecord::sole()->last_active_at);

        $this->travel(40)->seconds();
        $this->postJson('/presence/ping')->assertOk();
        $this->assertEquals(now(), LoginRecord::sole()->last_active_at);
    }

    public function test_signing_out_is_recorded(): void
    {
        $this->signIn();
        $this->post('/logout');

        $this->assertNotNull(LoginRecord::sole()->ended_at);
    }

    public function test_an_ended_record_logs_that_session_out(): void
    {
        $this->signIn();
        LoginRecord::sole()->update(['ended_at' => now()]);

        $this->post('/presence/ping')->assertRedirect('/login?from=other-device');
        $this->assertGuest();
        $this->get('/login?from=other-device')->assertSee('You were logged out from another device.');
        $this->assertSame(1, LoginRecord::count());
    }

    public function test_logging_out_the_others_keeps_this_device_and_other_people(): void
    {
        Event::fake([LoginsEnded::class]);
        $this->signIn();
        $mine   = LoginRecord::sole();
        $other  = $this->otherDevice();
        $asha   = $this->user('asha@example.com');
        $theirs = LoginRecord::create(['user_id' => $asha->id, 'last_active_at' => now()]);

        Livewire::actingAs($this->me)->test(Panel::class)
            ->call('toggleLogins')->assertSee('This device')->assertSee('Firefox')->assertSee('Log out all other devices')
            ->call('logOutOtherDevices')
            ->assertSee('All other devices are logged out.')->assertDontSeeHtml('wire:click="logOutOtherDevices"');

        $this->assertNull($mine->fresh()->ended_at);
        $this->assertNotNull($other->fresh()->ended_at);
        $this->assertNull($theirs->fresh()->ended_at);
        Event::assertDispatched(LoginsEnded::class, 1);
        $this->get('/chat')->assertOk();
    }

    public function test_remember_me_no_longer_signs_in_a_device_that_was_logged_out(): void
    {
        $name   = Auth::guard('web')->getRecallerName();
        $cookie = $this->post('/login', ['email' => 'me@example.com', 'password' => 'password', 'remember' => 'on'])->getCookie($name)->getValue();

        // The session has expired; the cookie signs in again and makes a new record
        $this->forgetBrowser();
        $this->withCookie($name, $cookie)->get('/chat')->assertOk();
        $this->assertSame(1, LoginRecord::count());

        $this->forgetBrowser();
        Livewire::actingAs($this->me->fresh())->test(Panel::class)->call('logOutOtherDevices');

        $this->forgetBrowser();
        $this->withCookie($name, $cookie)->get('/chat')->assertRedirect('/login');
    }

    public function test_the_same_browser_keeps_its_record_with_remember_me_and_replaces_it_after_a_new_sign_in(): void
    {
        $name     = Auth::guard('web')->getRecallerName();
        $remember = $this->post('/login', ['email' => 'me@example.com', 'password' => 'password', 'remember' => 'on'])->getCookie($name)->getValue();
        $record   = $this->get('/chat')->getCookie('login_record')->getValue();

        $this->forgetBrowser();
        $this->withCookies([$name => $remember, 'login_record' => $record])->get('/chat')->assertOk();
        $this->assertNull(LoginRecord::sole()->ended_at);

        $this->forgetBrowser();
        $this->withCookie('login_record', $record);
        $this->signIn();
        $this->assertNotNull(LoginRecord::find($record)->ended_at);
        $this->assertSame(1, LoginRecord::whereNull('ended_at')->count());
    }

    public function test_someone_elses_record_in_the_cookie_is_left_alone(): void
    {
        $theirs = LoginRecord::create(['user_id' => $this->user('asha@example.com')->id, 'last_active_at' => now()]);
        $this->withCookie('login_record', (string) $theirs->id);
        $this->signIn();

        $this->assertNull($theirs->fresh()->ended_at);
        $this->assertSame(1, LoginRecord::where('user_id', $this->me->id)->count());
    }

    public function test_a_new_password_ends_the_other_logins(): void
    {
        $this->signIn();
        $other = $this->otherDevice();

        Livewire::actingAs($this->me->fresh())->test(Panel::class)
            ->set('currentPassword', 'password')->set('newPasswordField', 'new-password')->set('confirmPasswordField', 'new-password')
            ->call('changePassword')->assertHasNoErrors();

        $this->assertNotNull($other->fresh()->ended_at);
        $this->assertNull(LoginRecord::where('id', '!=', $other->id)->sole()->ended_at);
    }

    public function test_the_history_shows_only_your_own_logins(): void
    {
        LoginRecord::create(['user_id' => $this->user('asha@example.com')->id, 'user_agent' => 'Firefox', 'ip_address' => '10.9.8.7', 'last_active_at' => now()]);

        Livewire::actingAs($this->me)->test(Panel::class)->call('toggleLogins')->assertDontSee('10.9.8.7');
    }

    public function test_old_records_are_removed_at_the_next_sign_in(): void
    {
        $old    = $this->otherDevice(['last_active_at' => now()->subDays(91)]);
        $recent = $this->otherDevice(['last_active_at' => now()->subDays(89)]);
        $this->signIn();

        $this->assertNull($old->fresh());
        $this->assertNotNull($recent->fresh());
    }

    public function test_device_names(): void
    {
        foreach ([
            self::CHROME . ' Edg/143.0' => 'Edge on Windows',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1 Version/18.0 Mobile Safari/604.1' => 'Safari on iPhone',
            'Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 Chrome/143.0 Mobile Safari/537.36' => 'Chrome on Android',
            'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0' => 'Firefox on Linux',
            '' => 'Unknown browser',
        ] as $agent => $name) {
            $this->assertSame($name, (new LoginRecord(['user_agent' => $agent]))->device());
        }
    }
}
