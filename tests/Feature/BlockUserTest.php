<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Livewire\Profile\Panel;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class BlockUserTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $pest;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->me   = $this->user('Me');
        $this->pest = $this->user('Pest');
        $this->chat = $this->conversation($this->pest, $this->me, 'accepted');
    }

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function conversation(User $from, User $to, string $status): Conversation
    {
        return Conversation::create([
            'user_one_id' => $from->id, 'user_two_id' => $to->id, 'status' => $status, 'last_message_at' => now(),
        ]);
    }

    private function messages(): int
    {
        return Message::where('conversation_id', $this->chat->id)->count();
    }

    public function test_block_stops_messages_both_ways_until_unblocked(): void
    {
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->call('blockUser', $this->pest->id)
            ->assertSet('blockedUserIds', [$this->pest->id])
            ->assertSee('You blocked Pest')
            ->assertDontSeeHtml('class="chat-input-area"')
            ->set('body', 'from me')->call('sendMessage');

        Livewire::actingAs($this->pest)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->assertSee("You can't send messages to this chat.", false)
            ->assertDontSee('You blocked')
            ->assertDontSee('Unblock')
            ->set('body', 'hello?')->call('sendMessage');

        $this->assertSame(0, $this->messages());

        // The blocked person cannot lift the block
        Livewire::actingAs($this->pest)->test(Chat::class)->call('unblockUser', $this->me->id);
        $this->assertTrue(User::blockedBetween($this->me->id, $this->pest->id));

        // The blocker can
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->call('unblockUser', $this->pest->id)
            ->assertSet('blockedUserIds', [])
            ->assertSeeHtml('class="chat-input-area"')
            ->set('body', 'ok again')->call('sendMessage');

        $this->assertSame(1, $this->messages());
    }

    public function test_reactions_and_forwards_into_a_blocked_chat_are_refused(): void
    {
        $friend  = $this->user('Friend');
        $other   = $this->conversation($this->me, $friend, 'accepted');
        $source  = Message::create(['conversation_id' => $other->id, 'sender_id' => $friend->id, 'body' => 'fwd me', 'type' => 'text']);
        $inChat  = Message::create(['conversation_id' => $this->chat->id, 'sender_id' => $this->pest->id, 'body' => 'old', 'type' => 'text']);

        DB::table('user_blocks')->insert(['blocker_id' => $this->pest->id, 'blocked_id' => $this->me->id]);

        $page = Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->call('toggleReaction', $inChat->id, '👍')
            ->call('forwardMessageDirect', $source->id, $this->chat->id)
            ->call('openForwardModal', $source->id)
            ->set('forwardSearch', 'Pest');

        $this->assertSame([], $page->get('forwardTargets'));
        $this->assertSame(0, DB::table('message_reactions')->count());
        $this->assertSame(1, $this->messages());   // only the old one
    }

    public function test_no_new_requests_and_pending_ones_are_hidden(): void
    {
        $stranger = $this->user('Stranger');
        $request  = $this->conversation($stranger, $this->me, 'pending');

        $page = Livewire::actingAs($this->me)->test(Chat::class);
        $this->assertCount(1, $page->get('pendingRequests'));

        $page->call('blockUser', $stranger->id);
        $this->assertCount(0, $page->get('pendingRequests'));

        // Accepting it anyway does nothing
        $page->call('acceptRequest', $request->id);
        $this->assertSame('pending', $request->fresh()->status);

        // The blocked person cannot send a fresh request either
        $request->delete();
        Livewire::actingAs($stranger)->test(Chat::class)->call('startConversation', $this->me->id);
        $this->assertNull(Conversation::where('user_one_id', $stranger->id)->where('user_two_id', $this->me->id)->first());
    }

    public function test_profile_panel_lists_blocked_people_and_can_unblock(): void
    {
        DB::table('user_blocks')->insert(['blocker_id' => $this->me->id, 'blocked_id' => $this->pest->id]);

        Livewire::actingAs($this->me)->test(Panel::class)
            ->assertSee('Pest')
            ->call('unblock', $this->pest->id)
            ->assertDispatched('blocks-changed')
            ->assertSee("You haven't blocked anyone.", false);

        $this->assertFalse(User::blockedBetween($this->me->id, $this->pest->id));
    }
}
