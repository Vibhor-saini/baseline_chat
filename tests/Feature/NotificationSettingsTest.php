<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_page_has_the_notification_settings_and_what_the_script_needs(): void
    {
        $this->withoutVite();

        $user = User::create([
            'name' => 'Me', 'email' => 'me@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active', 'status' => 'dnd',
        ]);

        $this->actingAs($user)->get(route('chat.index'))
            ->assertOk()
            ->assertSee('id="bcNotifySettings"', false)
            ->assertSee('id="bcNotifyDesktop"', false)
            ->assertSee('id="bcNotifySound"', false)
            ->assertSee('data-user-status="dnd"', false)
            ->assertSee('data-chat-url="' . route('chat.index') . '"', false);
    }
}
