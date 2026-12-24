<?php

namespace Tests\Feature;

use App\Livewire\Admin\Users\Index;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminUsersPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_search_from_page_two_still_finds_people_on_page_one(): void
    {
        $admin = User::factory()->create(['name' => 'Olive Admin', 'is_admin' => true]);
        User::factory()->count(12)->create(['name' => 'Someone Else']);

        // The newest person is on page 1
        $target = User::factory()->create(['name' => 'Zara Quill', 'created_at' => now()->addMinute()]);

        Livewire::actingAs($admin)->test(Index::class)
            ->call('gotoPage', 2)
            ->assertDontSee($target->name)
            ->set('search', 'Zara')
            ->assertSee($target->name)
            ->assertDontSee('No user matches your search.');
    }

    public function test_the_admins_own_row_only_offers_edit(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $other = User::factory()->create();

        Livewire::actingAs($admin)->test(Index::class)
            ->assertDontSeeHtml("openConfirm('delete', {$admin->id}")
            ->assertDontSeeHtml("openResetModal({$admin->id})")
            ->assertSeeHtml("openConfirm('delete', {$other->id}")
            ->assertSeeHtml("openResetModal({$other->id})");
    }
}
