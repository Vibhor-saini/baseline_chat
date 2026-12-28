<?php

namespace Tests\Feature;

use App\Events\ConversationUpdated;
use App\Events\MessageDelivered;
use App\Events\MessageRead;
use App\Events\MessageSent;
use App\Events\UserTyping;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class SelfChatTest extends TestCase
{
    use RefreshDatabase;

    private User $asha;
    private User $ravi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        [$this->asha, $this->ravi] = array_map(
            fn ($name) => User::factory()->create(['name' => $name, 'account_status' => 'active'])->fresh(), ['Asha', 'Ravi']);
    }

    private function open(): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::actingAs($this->asha)->test(Chat::class);
    }

    private function mine(): Conversation
    {
        return Conversation::selfChatOf($this->asha->id);
    }

    public function test_everyone_gets_exactly_one_chat_with_themselves(): void
    {
        $this->open()->assertSee('Asha (You)')->assertSee('Message yourself');
        $this->open();
        $this->assertSame(1, Conversation::where('user_one_id', $this->asha->id)->where('user_two_id', $this->asha->id)->count());

        // Ravi has his own, and never sees or opens hers
        $page = Livewire::actingAs($this->ravi)->test(Chat::class)->assertSee('Ravi (You)')->assertDontSee('Asha (You)');
        $page->call('selectConversation', $this->mine()->id)->assertForbidden();
    }

    public function test_a_note_is_kept_with_no_ticks_or_unread_count(): void
    {
        $chat = $this->mine();
        $page = $this->open()->call('selectConversation', $chat->id)
            ->assertSee('Only you see this chat.')
            ->set('body', 'Buy milk')->call('sendMessage')
            ->call('markDeliveredForOnlineRecipients', [$this->asha->id])
            ->assertSee('Buy milk')->assertDontSeeHtml('class="msg-tick"')->assertDontSeeHtml('class="you-label"')
            ->assertDontSee('Mark as Unread')->assertDontSeeHtml('wire:click="blockUser(' . $this->asha->id . ')"')
            ->assertDontSeeHtml('wire:click="showMessageInfo(');

        $note = Message::sole();
        $this->assertSame([$chat->id, $this->asha->id, null, null], [$note->conversation_id, $note->sender_id, $note->delivered_at, $note->read_at]);
        $this->assertSame(0, $page->get('unreadCounts')[$chat->id]);

        $page->call('showMessageInfo', $note->id)->assertSet('messageInfo', []);
        $page->call('markAsUnread', $chat->id)->assertSet('selectedConversationId', $chat->id);
        $page->call('deleteMessage', $note->id);
        $this->assertSoftDeleted($note);
    }

    public function test_only_my_own_other_devices_are_told(): void
    {
        Event::fake([MessageSent::class, ConversationUpdated::class, UserTyping::class]);
        $chat = $this->mine();
        $this->open()->call('selectConversation', $chat->id)->call('broadcastTyping', true)
            ->set('body', 'Note')->call('sendMessage');

        Event::assertNotDispatched(UserTyping::class);
        Event::assertDispatched(MessageSent::class, fn ($e) => $e->recipientIds === []);
        Event::assertDispatchedTimes(ConversationUpdated::class, 1);
        Event::assertDispatched(ConversationUpdated::class, fn ($e) => $e->userId === $this->asha->id && $e->conversationId === $chat->id);
    }

    public function test_it_is_found_by_name_in_every_search(): void
    {
        $chat = $this->mine();
        Conversation::create(['user_one_id' => $this->asha->id, 'user_two_id' => $this->ravi->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $note = $chat->messages()->create(['sender_id' => $this->asha->id, 'type' => 'text', 'body' => 'Wifi code 4411']);

        $page = $this->open()->set('search', 'asha');
        $this->assertSame(['Asha (You)'], array_column($page->get('searchResults'), 'name'));
        $page->call('openExistingConversation', $this->asha->id)->assertSet('selectedConversationId', $chat->id);

        foreach (['asha' => [$chat->id], '(you)' => [$chat->id], 'wifi' => [$chat->id]] as $words => $ids) {
            $page->set('conversationSearch', $words);
            $this->assertSame($ids, array_column($page->get('conversations'), 'id'), $words);
        }
        $page->set('conversationSearch', 'ravi');
        $this->assertNotContains($chat->id, array_column($page->get('conversations'), 'id'));

        $page->call('openForwardModal', $note->id)->set('forwardSearch', 'you');
        $this->assertSame([$chat->id], array_column($page->get('forwardTargets'), 'id'));
    }

    public function test_a_deleted_one_comes_back_empty_from_the_people_search(): void
    {
        $chat = $this->mine();
        $chat->messages()->create(['sender_id' => $this->asha->id, 'type' => 'text', 'body' => 'Old note']);
        $page = $this->open()->call('deleteConversation', $chat->id);
        $this->assertSame([], $page->get('conversations'));
        $this->assertSame([], $this->open()->get('conversations'), 'stays away after a reload');

        $page->call('startConversation', $this->asha->id)->assertSet('selectedConversationId', $chat->id)->assertDontSee('Old note');
        $this->assertSame([$chat->id], array_column($page->get('conversations'), 'id'));
    }

    public function test_a_message_forwarded_to_a_deleted_one_brings_it_back(): void
    {
        $chat   = $this->mine();
        $direct = Conversation::create(['user_one_id' => $this->ravi->id, 'user_two_id' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $said   = $direct->messages()->create(['sender_id' => $this->ravi->id, 'type' => 'text', 'body' => 'Meeting at 5']);

        $this->open()->call('deleteConversation', $chat->id)
            ->call('openForwardModal', $said->id)->call('forwardTo', $chat->id);

        $this->assertSame(1, $chat->messages()->count());
        $this->assertFalse((bool) DB::table('conversation_user')->where('conversation_id', $chat->id)->value('is_deleted'));
    }

    public function test_it_is_left_out_of_groups_and_tasks_are_for_me_only(): void
    {
        $note = $this->mine()->messages()->create(['sender_id' => $this->asha->id, 'type' => 'text', 'body' => 'Call the bank']);
        $page = $this->open()->call('selectConversation', $note->conversation_id)->call('openTaskModal', $note->id);

        $this->assertSame([['id' => $this->asha->id, 'name' => 'Me']], $page->instance()->taskPeople());
        $this->assertSame([], $page->instance()->groupContacts());
    }

    public function test_it_can_be_exported(): void
    {
        $chat = $this->mine();
        $chat->messages()->create(['sender_id' => $this->asha->id, 'type' => 'text', 'body' => 'Export me']);

        $text = $this->actingAs($this->asha)->get(route('chat.export', $chat->id))->assertOk()->streamedContent();
        $this->assertStringContainsString('Asha (You)', $text);
        $this->assertStringContainsString('Export me', $text);
        $this->actingAs($this->ravi)->get(route('chat.export', $chat->id))->assertNotFound();
    }

    /** With the same chat open in two windows, my own message must stay unread for the other person. */
    public function test_my_message_arriving_in_my_other_window_is_not_marked_read(): void
    {
        Event::fake([MessageDelivered::class, MessageRead::class]);
        $direct = Conversation::create(['user_one_id' => $this->ravi->id, 'user_two_id' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $page   = $this->open()->call('selectConversation', $direct->id);
        $sent   = $direct->messages()->create(['sender_id' => $this->asha->id, 'type' => 'text', 'body' => 'From my phone']);

        $page->call('appendMessage', ['id' => $sent->id, 'conversation_id' => $direct->id])->assertSee('From my phone');

        $this->assertNull($sent->fresh()->read_at);
        $this->assertSame(1, $direct->unreadCountFor($this->ravi->id));
        Event::assertNotDispatched(MessageRead::class);
    }
}
