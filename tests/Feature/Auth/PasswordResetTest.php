<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_link_screen_can_be_rendered(): void
    {
        $response = $this->get('/forgot-password');

        $response->assertStatus(200);
    }

    public function test_reset_password_link_can_be_requested(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPasswordNotification::class);
    }

    public function test_a_failed_email_is_not_shown_as_sent(): void
    {
        $user = User::factory()->create();
        Notification::shouldReceive('send')->once()->andThrow(new \RuntimeException('Domain not verified'));

        $this->post('/forgot-password', ['email' => $user->email])
            ->assertSessionHasErrors('email')
            ->assertSessionMissing('status');
    }

    public function test_reset_password_screen_can_be_rendered(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($notification) {
            $response = $this->get('/reset-password/'.$notification->token);

            $response->assertStatus(200);

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPasswordNotification::class, function ($notification) use ($user) {
            $response = $this->post('/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login'));

            return true;
        });
    }

    private function reset(User $user, string $token, string $password)
    {
        return $this->from('/reset-password/x')->post('/reset-password', [
            'token' => $token, 'email' => $user->email,
            'password' => $password, 'password_confirmation' => $password,
        ]);
    }

    public function test_reset_page_cannot_be_used_to_guess_a_password(): void
    {
        $user = User::factory()->create();

        $this->reset($user, 'fake-token', 'password')->assertSessionHasErrors('email')->assertSessionDoesntHaveErrors('password');
        $right = session('errors')->all();

        $this->reset($user, 'fake-token', 'wrong-guess');
        $this->assertSame($right, session('errors')->all()); // same answer either way

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_real_reset_link_still_refuses_the_current_password(): void
    {
        $user  = User::factory()->create();
        $token = Password::createToken($user);

        $this->reset($user, $token, 'password')->assertSessionHasErrors('password');
        $this->reset($user, $token, 'new-password')->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_reset_attempts_are_limited(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 6) as $i) {
            $this->reset($user, 'fake-token', "guess-number-$i")->assertRedirect();
        }
        $this->reset($user, 'fake-token', 'guess-number-7')->assertTooManyRequests();
    }
}
