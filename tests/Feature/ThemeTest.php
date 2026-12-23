<?php

namespace Tests\Feature;

use App\Livewire\Profile\Panel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ThemeTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create([
            'name' => 'Me', 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    public function test_dark_is_the_default(): void
    {
        $this->withoutVite()->actingAs($this->user())->get(route('chat.index'))
            ->assertOk()->assertSee('data-theme="dark"', false);
    }

    public function test_the_chosen_theme_is_remembered_and_put_on_the_page(): void
    {
        $user = $this->user();
        Livewire::actingAs($user)->test(Panel::class)->call('changeTheme', 'light')->assertSet('theme', 'light');

        $this->withoutVite()->actingAs($user->fresh())->get(route('chat.index'))
            ->assertSee('data-theme="light"', false);
    }

    public function test_unknown_themes_are_ignored(): void
    {
        $user = $this->user();
        Livewire::actingAs($user)->test(Panel::class)->call('changeTheme', '"><script>')->assertSet('theme', 'dark');

        $this->assertSame('dark', $user->fresh()->theme);
    }

    public function test_light_dark_always_gets_two_colours(): void
    {
        // A light-dark() with one colour makes the browser drop the whole line
        $files = [resource_path('css/chat.css'), resource_path('views/layouts/app.blade.php')];
        foreach ($files as $file) {
            preg_match_all('/light-dark\(((?:[^()]|\([^()]*\))*)\)/', preg_replace('#/\*.*?\*/#s', '', file_get_contents($file)), $found);
            $this->assertNotEmpty($found[1]);
            foreach ($found[1] as $inside) {
                $this->assertSame(1, substr_count(preg_replace('/\([^()]*\)/', '', $inside), ','), "$file: $inside");
            }
        }
    }
}
