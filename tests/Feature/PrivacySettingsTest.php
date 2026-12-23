<?php

namespace Tests\Feature;

use App\Events\MessageDelivered;
use App\Events\MessageRead;
use App\Events\PrivacyChanged;
use App\Events\UserProfileUpdated;
use App\Livewire\Chat\Index as Chat;
use App\Livewire\Profile\Panel;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class PrivacySettingsTest extends TestCase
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

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active', 'last_seen' => now()->subHour(),
        ])->fresh();
    }

    private function say(User $from, string $body = 'Hi'): Message
    {
        return Message::create(['conversation_id' => $this->chat->id, 'sender_id' => $from->id, 'type' => 'text', 'body' => $body]);
    }

    private function open(User $as)
    {
        return Livewire::actingAs($as->fresh())->test(Chat::class)->call('selectConversation', $this->chat->id);
    }

    public function test_both_settings_start_on_and_are_saved_from_the_profile_panel(): void
    {
        Event::fake([PrivacyChanged::class, UserProfileUpdated::class]);

        Livewire::actingAs($this->me)->test(Panel::class)
            ->assertSet('showLastSeen', true)->assertSet('showReadReceipts', true)
            ->set('showLastSeen', false)->assertDispatched('privacy-changed', showLastSeen: false)
            ->set('showReadReceipts', false);

        $this->assertFalse($this->me->fresh()->show_last_seen);
        $this->assertFalse($this->me->fresh()->show_read_receipts);
        Event::assertDispatched(PrivacyChanged::class, 1);
    }

    public function test_hidden_last_seen_is_hidden_both_ways(): void
    {
        $this->open($this->me)->assertSee('Last seen 1 hour ago');

        $this->asha->update(['show_last_seen' => false]);

        $this->open($this->me)->assertSee('Last seen hidden')->assertDontSee('1 hour ago');
        $this->open($this->asha)->assertSee('Last seen hidden')->assertDontSee('1 hour ago');
    }

    public function test_profile_card_does_not_give_away_a_hidden_person(): void
    {
        $this->asha->update(['show_last_seen' => false, 'last_seen' => now(), 'status' => 'busy']);

        $this->actingAs($this->me)->getJson(route('user.profile-card', $this->asha->id))
            ->assertJson(['is_online_db' => false, 'status' => 'offline', 'db_status' => 'offline']);
    }

    public function test_status_updates_do_not_carry_a_hidden_persons_status(): void
    {
        $event = new UserProfileUpdated($this->asha->id, '', 'busy', 'Asha');
        $this->assertSame('busy', $event->broadcastWith()['status']);

        $this->asha->update(['show_last_seen' => false]);
        $this->assertSame('hidden', $event->broadcastWith()['status']);
    }

    public function test_with_receipts_on_the_sender_is_told(): void
    {
        $msg = $this->say($this->me);
        Event::fake([MessageRead::class]);

        $this->open($this->asha);

        $this->assertSame('read', $msg->fresh()->deliveryStatus());
        Event::assertDispatched(MessageRead::class, fn ($e) => $e->fromMessageId === $msg->id);
    }

    public function test_either_person_turning_receipts_off_keeps_ticks_grey_but_clears_unread(): void
    {
        foreach ([$this->asha, $this->me] as $whoHides) {
            User::query()->update(['show_read_receipts' => true]);
            $whoHides->fresh()->update(['show_read_receipts' => false]);
            $msg = $this->say($this->me);
            Event::fake([MessageRead::class]);

            $this->open($this->asha)->assertSet('unreadCounts.' . $this->chat->id, 0);

            $this->assertNotNull($msg->fresh()->read_at);
            $this->assertSame('delivered', $msg->fresh()->deliveryStatus());
            Event::assertNotDispatched(MessageRead::class);

            $this->open($this->me)->call('showMessageInfo', $msg->id)
                ->assertSet('messageInfo.read', null)->assertSee('Read receipts are off');
        }
    }

    public function test_a_message_arriving_in_the_open_chat_follows_the_setting(): void
    {
        $this->asha->update(['show_read_receipts' => false]);
        $page = $this->open($this->asha);
        $msg  = $this->say($this->me);
        Event::fake([MessageRead::class]);

        $page->call('appendMessage', ['id' => $msg->id, 'conversation_id' => $this->chat->id]);

        $this->assertNotNull($msg->fresh()->read_at);
        $this->assertSame('delivered', $msg->fresh()->deliveryStatus());
        Event::assertNotDispatched(MessageRead::class);
    }

    public function test_turning_receipts_back_on_does_not_reveal_old_reads(): void
    {
        $this->asha->update(['show_read_receipts' => false]);
        $old = $this->say($this->me, 'Old');
        $this->open($this->asha);

        $this->asha->update(['show_read_receipts' => true]);
        $mine = $this->open($this->me);
        $new  = $this->say($this->me, 'New');
        $this->open($this->asha);

        $this->assertSame('delivered', $old->fresh()->deliveryStatus());
        $this->assertSame('read', $new->fresh()->deliveryStatus());

        // The live update for "New" leaves "Old" grey on the sender's page
        Livewire::actingAs($this->me);
        $mine->call('markConversationRead', $this->chat->id, now()->toISOString());
        $this->assertSame('delivered', $mine->get('messages')[0]->deliveryStatus());
    }

    public function test_messages_still_turn_delivered_when_online_status_is_hidden(): void
    {
        $this->asha->update(['show_last_seen' => false]);
        $msg = $this->say($this->me);
        Event::fake([MessageDelivered::class]);

        Livewire::actingAs($this->asha->fresh())->test(Chat::class)->call('markIncomingDelivered');

        $this->assertSame('delivered', $msg->fresh()->deliveryStatus());
        $this->assertNull($msg->fresh()->read_at);
        Event::assertDispatched(MessageDelivered::class, 1);
    }

    public function test_a_hidden_person_is_refused_on_the_online_list(): void
    {
        $join = \Illuminate\Support\Facades\Broadcast::driver()->getChannels()['presence.chat'];

        $this->assertSame($this->asha->id, $join($this->asha)['id']);
        $this->asha->update(['show_last_seen' => false]);
        $this->assertFalse($join($this->asha));
    }
}
