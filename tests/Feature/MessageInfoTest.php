<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MessageInfoTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->me   = $this->user('Me');
        $this->asha = $this->user('Asha');
        $this->chat = Conversation::create([
            'user_one_id' => $this->me->id, 'user_two_id' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function message(User $from, array $extra = []): Message
    {
        return Message::create(array_merge([
            'conversation_id' => $this->chat->id, 'sender_id' => $from->id, 'body' => 'Report bhej diya', 'type' => 'text',
        ], $extra));
    }

    public function test_info_shows_sent_delivered_and_read_times(): void
    {
        $this->travelTo(now()->setTime(15, 45));
        $msg = $this->message($this->me, [
            'delivered_at' => now()->setTime(15, 46),
            'read_at'      => now()->setTime(16, 10),
        ]);

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->call('showMessageInfo', $msg->id)
            ->assertSet('messageInfo.preview', 'Report bhej diya')
            ->assertSet('messageInfo.sent', 'Today, 3:45 PM')
            ->assertSet('messageInfo.delivered', 'Today, 3:46 PM')
            ->assertSet('messageInfo.read', 'Today, 4:10 PM')
            ->assertSee('Message info')
            ->call('closeMessageInfo')
            ->assertSet('messageInfo', [])
            ->assertDontSee('Message info');
    }

    public function test_unread_message_says_so_and_refreshes_after_it_is_read(): void
    {
        $msg  = $this->message($this->me);
        $page = Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->call('showMessageInfo', $msg->id)
            ->assertSet('messageInfo.delivered', null)
            ->assertSet('messageInfo.read', null)
            ->assertSee('Not read yet')
            ->assertSee('Not delivered yet');

        $msg->update(['delivered_at' => now(), 'read_at' => now()]);
        $page->call('markConversationRead', $this->chat->id, now()->toDateTimeString())
            ->assertSet('messageInfo.read', 'Today, ' . now()->format('g:i A'))
            ->assertDontSee('Not read yet');
    }

    public function test_no_info_for_their_messages_other_chats_or_deleted_messages(): void
    {
        $theirs  = $this->message($this->asha);
        $deleted = $this->message($this->me);
        $deleted->delete();

        $ravi      = $this->user('Ravi');
        $otherChat = Conversation::create([
            'user_one_id' => $ravi->id, 'user_two_id' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);
        $notMine = Message::create(['conversation_id' => $otherChat->id, 'sender_id' => $ravi->id, 'body' => 'secret', 'type' => 'text']);

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->call('showMessageInfo', $theirs->id)
            ->assertSet('messageInfo', [])
            ->call('showMessageInfo', $deleted->id)
            ->assertSet('messageInfo', [])
            ->call('showMessageInfo', $notMine->id)
            ->assertSet('messageInfo', []);
    }

    public function test_older_dates_show_day_and_month(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 22)->setTime(10, 0));
        $msg = $this->message($this->me, ['delivered_at' => now()->subDay()->setTime(9, 2)]);
        $msg->forceFill(['created_at' => now()->setDate(2026, 12, 18)->setTime(11, 30)])->save();

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->call('showMessageInfo', $msg->id)
            ->assertSet('messageInfo.sent', '18 Dec, 11:30 AM')
            ->assertSet('messageInfo.delivered', 'Yesterday, 9:02 AM');
    }
}
