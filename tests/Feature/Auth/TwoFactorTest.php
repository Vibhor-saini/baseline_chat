<?php

namespace Tests\Feature\Auth;

use App\Livewire\Admin\Users\Index as AdminUsers;
use App\Livewire\Profile\Panel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private Google2FA $phone;   // plays the part of the app on the phone

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->phone = new Google2FA();
    }

    private function user(array $with = []): User
    {
        return User::factory()->create($with + ['account_status' => 'active'])->fresh();
    }

    /** A user with two-factor on. Returns [user, secret, recovery codes]. */
    private function protectedUser(array $with = []): array
    {
        $user   = $this->user($with);
        $secret = $this->phone->generateSecretKey(32);
        $codes  = $user->enableTwoFactor($secret, $this->phone->getCurrentOtp($secret));
        $user->forceFill(['two_factor_step' => null])->save();   // as if it was turned on long ago

        return [$user, $secret, $codes];
    }

    private function signIn(User $user, array $with = [])
    {
        return $this->post('/login', $with + ['email' => $user->email, 'password' => 'password']);
    }

    private function wrongCode(string $secret): string
    {
        $near = [];
        foreach ([-2, -1, 0, 1, 2] as $i) $near[] = $this->phone->oathTotp($secret, $this->phone->getTimestamp() + $i);
        for ($code = 100000; in_array((string) $code, $near, true); $code++);

        return (string) $code;
    }

    /* ── Signing in ──────────────────────────────────────────────────── */

    public function test_the_password_alone_does_not_sign_in(): void
    {
        [$user] = $this->protectedUser();

        $this->signIn($user)->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
        $this->get('/chat')->assertRedirect(route('login'));
        $this->get('/two-factor')->assertOk()->assertSee('Enter your code');
    }

    public function test_the_code_signs_in_and_goes_to_the_page_that_was_asked_for(): void
    {
        [$user, $secret] = $this->protectedUser();
        $this->get('/profile');   // sent to login
        $this->signIn($user);

        $code = $this->phone->getCurrentOtp($secret);
        $this->post('/two-factor', ['code' => substr($code, 0, 3) . ' ' . substr($code, 3)])->assertRedirect('/profile');
        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('two_factor'));
    }

    public function test_remember_me_is_kept_through_the_code_step(): void
    {
        [$user, $secret] = $this->protectedUser();
        $remember = auth()->guard()->getRecallerName();

        $this->signIn($user, ['remember' => 'on'])->assertCookieMissing($remember);
        $this->post('/two-factor', ['code' => $this->phone->getCurrentOtp($secret)])->assertCookie($remember);
    }

    public function test_a_code_works_only_once(): void
    {
        [$user, $secret] = $this->protectedUser();
        $code = $this->phone->getCurrentOtp($secret);
        $this->signIn($user);
        $this->post('/two-factor', ['code' => $code]);
        $this->post('/logout');

        $this->signIn($user);
        $this->post('/two-factor', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_recovery_code_works_once(): void
    {
        [$user, , $codes] = $this->protectedUser();
        $this->assertCount(8, array_unique($codes));
        $this->signIn($user);
        $this->post('/two-factor', ['code' => strtoupper(str_replace('-', ' ', $codes[3]))]);
        $this->assertAuthenticatedAs($user);
        $this->assertCount(7, $user->fresh()->two_factor_recovery);
        $this->post('/logout');

        $this->signIn($user);
        $this->post('/two-factor', ['code' => $codes[3]])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_wrong_codes_are_limited_even_in_a_new_session(): void
    {
        [$user, $secret] = $this->protectedUser();
        $this->signIn($user);
        $this->post('/two-factor', ['code' => ['x']])->assertSessionHasErrors('code');
        for ($i = 0; $i < 4; $i++) $this->post('/two-factor', ['code' => $this->wrongCode($secret)])->assertSessionHasErrors('code');

        $this->flushSession();
        $this->signIn($user);
        $this->post('/two-factor', ['code' => $this->phone->getCurrentOtp($secret)])->assertSessionHasErrors('code');
        $this->assertStringContainsString('Too many', session('errors')->first('code'));
        $this->assertGuest();

        $this->travel(6)->minutes();
        $this->post('/two-factor', ['code' => $this->phone->getCurrentOtp($secret)]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_code_page_needs_a_fresh_right_password(): void
    {
        [$user, $secret] = $this->protectedUser();
        $this->get('/two-factor')->assertRedirect(route('login'));
        $this->post('/two-factor', ['code' => $this->phone->getCurrentOtp($secret)])->assertRedirect(route('login'));
        $this->signIn($user, ['password' => 'wrong'])->assertSessionHasErrors('email');
        $this->get('/two-factor')->assertRedirect(route('login'));

        // Waited too long
        $this->signIn($user);
        $this->travel(11)->minutes();
        $this->post('/two-factor', ['code' => $this->phone->getCurrentOtp($secret)])->assertRedirect(route('login'));

        // Password changed in between
        $this->signIn($user);
        $user->update(['password' => 'another-password']);
        $this->post('/two-factor', ['code' => $this->phone->getCurrentOtp($secret)])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_people_without_it_sign_in_as_before(): void
    {
        $user = $this->user();
        $this->signIn($user)->assertRedirect(route('chat.index', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    /* ── Profile panel ───────────────────────────────────────────────── */

    public function test_turning_it_on(): void
    {
        $user  = $this->user();
        $panel = Livewire::actingAs($user)->test(Panel::class)
            ->call('startTwoFactor', 'on')
            ->set('twoFactorPassword', 'wrong')->call('confirmTwoFactorPassword')->assertHasErrors('twoFactorPassword')
            ->assertSet('twoFactorSecret', '')
            ->set('twoFactorPassword', 'password')->call('confirmTwoFactorPassword')->assertHasNoErrors()
            ->assertSeeHtml('<svg')->assertSet('twoFactorPassword', '');
        $secret = $panel->get('twoFactorSecret');
        $this->assertFalse($user->fresh()->hasTwoFactor());

        $panel->set('twoFactorCode', $this->wrongCode($secret))->call('finishTwoFactor')->assertHasErrors('twoFactorCode');
        $this->assertFalse($user->fresh()->hasTwoFactor());

        $panel->set('twoFactorCode', $this->phone->getCurrentOtp($secret))->call('finishTwoFactor')->assertHasNoErrors()
            ->assertSee('Save these recovery codes')->assertSet('twoFactorSecret', '');
        $this->assertTrue($user->fresh()->hasTwoFactor());
        $first = $panel->get('twoFactorRecovery')[0];
        $panel->assertSee($first)->call('resetTwoFactor')->assertDontSee($first)->assertSee('Recovery codes left: 8');

        // Nothing readable in the database, or when the user is turned into JSON
        $row = DB::table('users')->find($user->id);
        $this->assertStringNotContainsString($secret, $row->two_factor_secret);
        $this->assertStringNotContainsString($first, $row->two_factor_recovery);
        $this->assertStringNotContainsString('two_factor', $user->fresh()->toJson());
    }

    public function test_turning_it_off_and_new_recovery_codes_need_the_password(): void
    {
        [$user, , $old] = $this->protectedUser();
        $panel = Livewire::actingAs($user)->test(Panel::class)
            ->call('confirmTwoFactorPassword')
            ->call('startTwoFactor', 'codes')->set('twoFactorPassword', 'password')->call('confirmTwoFactorPassword');
        $new = $panel->get('twoFactorRecovery');
        $this->assertCount(8, $new);
        $this->assertFalse($user->useTwoFactorCode($old[0]));
        $this->assertTrue($user->useTwoFactorCode($new[0]));

        $panel->call('startTwoFactor', 'off')->set('twoFactorPassword', 'nope')->call('confirmTwoFactorPassword');
        $this->assertTrue($user->fresh()->hasTwoFactor());
        $panel->set('twoFactorPassword', 'password')->call('confirmTwoFactorPassword');
        $this->assertFalse($user->fresh()->hasTwoFactor());
        $this->assertNull($user->fresh()->two_factor_recovery);
    }

    public function test_password_guessing_in_the_panel_is_limited(): void
    {
        [$user] = $this->protectedUser();
        $panel = Livewire::actingAs($user)->test(Panel::class)->call('startTwoFactor', 'off');
        for ($i = 0; $i < 5; $i++) $panel->set('twoFactorPassword', "guess$i")->call('confirmTwoFactorPassword');
        $panel->set('twoFactorPassword', 'password')->call('confirmTwoFactorPassword')->assertSee('Too many tries');
        $this->assertTrue($user->fresh()->hasTwoFactor());
    }

    /* ── Lost phone ──────────────────────────────────────────────────── */

    public function test_an_admin_can_turn_it_off_for_someone_else_only(): void
    {
        [$user]  = $this->protectedUser(['name' => 'Asha']);
        [$admin] = $this->protectedUser(['is_admin' => true]);

        $page = Livewire::actingAs($admin)->test(AdminUsers::class)->assertSee('Reset 2FA')
            ->call('openConfirm', 'two-factor', $user->id, 'two-factor')->assertSee('Turn off two-factor login?')
            ->call('executeConfirm')->assertDontSee('Reset 2FA');
        $this->assertFalse($user->fresh()->hasTwoFactor());

        $page->call('turnOffTwoFactor', $admin->id);
        $this->assertTrue($admin->fresh()->hasTwoFactor());
    }

    public function test_the_command_turns_it_off(): void
    {
        [$user] = $this->protectedUser();
        $this->artisan('two-factor:off', ['email' => 'nobody@example.com'])->assertExitCode(1);
        $this->artisan('two-factor:off', ['email' => $user->email])->assertExitCode(0);
        $this->assertFalse($user->fresh()->hasTwoFactor());
    }
}
