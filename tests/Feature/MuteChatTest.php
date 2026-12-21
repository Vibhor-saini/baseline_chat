<?php

namespace Tests\Feature;

use App\Events\MessageSent;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class MuteChatTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $friend;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->me     = $this->user('Me');
        $this->friend = $this->user('Friend');
        $this->chat   = Conversation::create([
            'user_one_id' => $this->me->id, 'user_two_id' => $this->friend->id,
            'status' => 'accepted', 'last_message_at' => now(),
        ]);
    }

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function mutedUntil(User $user)
    {
        return DB::table('conversation_user')
            ->where('conversation_id', $this->chat->id)->where('user_id', $user->id)
            ->value('muted_until');
    }

    private function newMessageFor(User $from): array
    {
        $message = Message::create([
            'conversation_id' => $this->chat->id, 'sender_id' => $from->id, 'body' => 'hi', 'type' => 'text',
        ]);

        return (new MessageSent($message))->broadcastWith()['message'];
    }

    public function test_muting_a_chat_shows_it_as_muted_and_only_for_that_person(): void
    {
        $page = Livewire::actingAs($this->me)->test(Chat::class)
            ->call('muteConversation', $this->chat->id, '8h')
            ->assertSet('mutedConvIds', [$this->chat->id])
            ->assertSee('conv-muted-icon', false)
            ->assertSee('Unmute');

        $until = \Illuminate\Support\Carbon::parse($this->mutedUntil($this->me));
        $this->assertTrue($until->between(now()->addHours(7), now()->addHours(9)));

        $page->call('unmuteConversation', $this->chat->id)->assertSet('mutedConvIds', []);
        $this->assertNull($this->mutedUntil($this->me));

        // Muting is only for the person who did it
        Livewire::actingAs($this->me)->test(Chat::class)->call('muteConversation', $this->chat->id, '8h');
        Livewire::actingAs($this->friend)->test(Chat::class)->assertSet('mutedConvIds', []);
    }

    public function test_mute_options_and_checks(): void
    {
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('muteConversation', $this->chat->id, 'always');
        $this->assertSame(9999, \Illuminate\Support\Carbon::parse($this->mutedUntil($this->me))->year);

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('muteConversation', $this->chat->id, '1w');
        $this->assertTrue(\Illuminate\Support\Carbon::parse($this->mutedUntil($this->me))->isAfter(now()->addDays(6)));

        // An unknown length is ignored
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('muteConversation', $this->chat->id, 'forever-and-ever');
        $this->assertTrue(\Illuminate\Support\Carbon::parse($this->mutedUntil($this->me))->isAfter(now()->addDays(6)));

        // Someone outside the chat cannot mute it for themselves
        $stranger = $this->user('Stranger');
        Livewire::actingAs($stranger)->test(Chat::class)
            ->call('muteConversation', $this->chat->id, '8h');
        $this->assertNull($this->mutedUntil($stranger));
    }

    public function test_an_expired_mute_no_longer_counts(): void
    {
        DB::table('conversation_user')->insert([
            'conversation_id' => $this->chat->id, 'user_id' => $this->me->id,
            'muted_until' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        Livewire::actingAs($this->me)->test(Chat::class)->assertSet('mutedConvIds', []);
        $this->assertFalse($this->newMessageFor($this->friend)['recipient_muted']);
    }

    public function test_the_new_message_event_says_whether_the_recipient_muted_the_chat(): void
    {
        $this->assertFalse($this->newMessageFor($this->friend)['recipient_muted']);

        Livewire::actingAs($this->me)->test(Chat::class)->call('muteConversation', $this->chat->id, '8h');

        $this->assertTrue($this->newMessageFor($this->friend)['recipient_muted']);   // I muted it
        $this->assertFalse($this->newMessageFor($this->me)['recipient_muted']);      // friend did not
    }
}
