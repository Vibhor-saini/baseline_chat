<?php

namespace Tests\Feature;

use App\Events\UserProfileUpdated;
use App\Livewire\Chat\Index;
use App\Livewire\Profile\Panel;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class StatusTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_status_text_is_saved_shown_to_others_and_removed(): void
    {
        Event::fake([UserProfileUpdated::class]);
        [$me, $other] = User::factory()->count(2)->create();
        $chat = Conversation::create(['user_one_id' => $me->id, 'user_two_id' => $other->id, 'requested_by' => $me->id, 'status' => 'accepted']);

        $panel = Livewire::actingAs($me)->test(Panel::class)
            ->set('statusQuote', "  In a \n meeting ")->call('saveStatusText')
            ->assertHasNoErrors()->assertSee('Others see:');
        $this->assertSame('In a meeting', $me->fresh()->statusNote());
        Event::assertDispatched(UserProfileUpdated::class, fn ($e) => $e->statusQuote === 'In a meeting');

        Livewire::actingAs($other)->test(Index::class)->call('selectConversation', $chat->id)->assertSee('In a meeting');
        $this->actingAs($other)->getJson("/user/{$me->id}/profile-card")->assertJsonPath('status_quote', 'In a meeting');

        $this->actingAs($me);
        $panel->call('clearStatusText')->assertDontSee('Others see:');
        $this->assertNull($me->fresh()->status_quote);
    }

    public function test_a_status_text_goes_away_when_its_time_is_over(): void
    {
        $me = User::factory()->create();

        Livewire::actingAs($me)->test(Panel::class)
            ->set('statusQuote', 'Lunch break')->set('statusClear', '30')->call('saveStatusText');
        $this->assertSame('Lunch break', $me->fresh()->statusNote());

        $this->travel(31)->minutes();
        $this->assertSame('', $me->fresh()->statusNote());
        Livewire::actingAs($me->fresh())->test(Panel::class)->assertSet('statusQuote', '')->assertDontSee('Others see:');
    }

    public function test_a_long_status_text_is_refused_and_saving_the_profile_keeps_the_text(): void
    {
        $me = User::factory()->create(['status_quote' => 'On leave']);

        Livewire::actingAs($me)->test(Panel::class)
            ->set('statusQuote', str_repeat('a', 101))->call('saveStatusText')->assertHasErrors('statusQuote')
            ->set('name', 'New Name')->call('save');

        $this->assertSame(['New Name', 'On leave'], [$me->fresh()->name, $me->fresh()->status_quote]);
    }
}
