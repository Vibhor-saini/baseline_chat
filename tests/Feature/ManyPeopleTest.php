<?php

namespace Tests\Feature;

use App\Events\MessageDelivered;
use App\Events\MessageSent;
use App\Livewire\Chat\Index;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class ManyPeopleTest extends TestCase
{
    use RefreshDatabase;

    private function chat(User $a, User $b): Conversation
    {
        return Conversation::create(['user_one_id' => $a->id, 'user_two_id' => $b->id, 'requested_by' => $a->id, 'status' => 'accepted']);
    }

    public function test_a_browser_reports_that_messages_arrived_without_drawing_the_page(): void
    {
        [$me, $asha, $ravi] = User::factory()->count(3)->create();
        $mine  = Message::create(['conversation_id' => $this->chat($me, $asha)->id, 'sender_id' => $me->id, 'body' => 'a', 'type' => 'text']);
        $reply = Message::create(['conversation_id' => $mine->conversation_id, 'sender_id' => $asha->id, 'body' => 'b', 'type' => 'text']);
        $other = Message::create(['conversation_id' => $this->chat($me, $ravi)->id, 'sender_id' => $me->id, 'body' => 'c', 'type' => 'text']);
        Event::fake([MessageDelivered::class]);

        $this->postJson('/chat/delivered')->assertUnauthorized();
        $this->actingAs($asha)->postJson('/chat/delivered')->assertOk();

        $this->assertNotNull($mine->fresh()->delivered_at);
        $this->assertNull($reply->fresh()->delivered_at, 'My own message has not reached the other person');
        $this->assertNull($other->fresh()->delivered_at, 'Somebody else’s chat');
        Event::assertDispatched(MessageDelivered::class, 1);
    }

    public function test_messages_missed_while_the_connection_was_gone_are_loaded(): void
    {
        [$me, $asha] = User::factory()->count(2)->create();
        $chat = $this->chat($me, $asha);
        Message::create(['conversation_id' => $chat->id, 'sender_id' => $asha->id, 'body' => 'before', 'type' => 'text']);

        $page   = Livewire::actingAs($me)->test(Index::class)->call('selectConversation', $chat->id)->assertSee('before');
        $missed = Message::create(['conversation_id' => $chat->id, 'sender_id' => $asha->id, 'body' => 'came meanwhile', 'type' => 'text']);

        $page->call('catchUp')->assertSee('came meanwhile');
        $this->assertCount(2, $page->get('messages'));
        $this->assertNotNull($missed->fresh()->read_at);
        $page->call('catchUp');
        $this->assertCount(2, $page->get('messages'), 'Not added twice');
    }

    public function test_the_longest_hindi_message_fits_in_a_live_update(): void
    {
        [$me, $asha] = User::factory()->count(2)->create();
        $chat  = $this->chat($me, $asha);
        $long  = str_repeat('क', 2000);
        $first = Message::create(['conversation_id' => $chat->id, 'sender_id' => $asha->id, 'body' => $long, 'type' => 'text']);
        $reply = Message::create(['conversation_id' => $chat->id, 'sender_id' => $me->id, 'body' => $long, 'type' => 'text', 'reply_to_id' => $first->id, 'forwarded_from_id' => $first->id]);

        $sent = json_encode(['name' => 'message.sent', 'data' => json_encode((new MessageSent($reply))->broadcastWith()), 'channels' => array_fill(0, 51, 'private-user.100000')]);
        $this->assertLessThan(config('reverb.servers.reverb.max_request_size'), strlen($sent));
    }
}
