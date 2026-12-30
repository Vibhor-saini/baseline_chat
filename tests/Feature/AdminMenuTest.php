<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminMenuTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = ['dashboard', 'users.index', 'users.create', 'users.import', 'teams.manage', 'tod.report', 'reports.index', 'activity.index'];

    private function user(bool $admin): User
    {
        return User::factory()->create(['is_admin' => $admin, 'account_status' => 'active']);
    }

    /** The menu on the left, without the tabs of the page. */
    private function rail(string $url): string
    {
        return strstr(strstr($this->get($url)->assertOk()->getContent(), '<aside class="nav-rail">'), '</nav>', true);
    }

    public function test_the_menu_has_one_admin_button_and_the_pages_have_tabs(): void
    {
        $this->withoutVite()->actingAs($this->user(true));

        $rail = $this->rail('/chat');
        $this->assertSame(4, substr_count($rail, 'class="nav-link'));   // Chat, Groups, Teams, Admin
        $this->assertStringContainsString(route('dashboard'), $rail);
        $this->assertStringNotContainsString(route('users.index'), $rail);
        $this->get('/chat')->assertDontSee('class="admin-tabs"', false);

        foreach (self::PAGES as $page) {
            $html = $this->get(route($page))->assertOk()->assertSee('class="admin-tabs"', false)->getContent();
            $tabs = strstr(strstr($html, '<nav class="admin-tabs"'), '</nav>', true);
            foreach (['dashboard', 'users.index', 'teams.manage', 'tod.report', 'reports.index', 'activity.index'] as $to) $this->assertStringContainsString('href="' . route($to) . '"', $tabs);
            $this->assertSame(1, substr_count($tabs, 'aria-current="page"'), $page);
            $this->assertSame(1, preg_match_all('/class="nav-link active"/', $this->rail(route($page))), $page);
        }
    }

    public function test_members_do_not_see_it(): void
    {
        $this->withoutVite()->actingAs($this->user(false));

        $this->assertSame(3, substr_count($this->rail('/chat'), 'class="nav-link'));
        $this->get('/chat')->assertDontSee(route('dashboard'))->assertDontSee('class="admin-tabs"', false);
    }
}
