<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** The chat page stays quick when there are many chats and messages. */
class SpeedTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->me = User::factory()->create(['account_status' => 'active']);
    }

    private function chats(int $count, int $messages = 3): array
    {
        return User::factory()->count($count)->create(['account_status' => 'active'])->map(function ($other) use ($messages) {
            $chat = Conversation::create(['user_one_id' => $this->me->id, 'user_two_id' => $other->id, 'status' => 'accepted', 'last_message_at' => now()]);
            for ($i = 0; $i < $messages; $i++) {
                Message::create(['conversation_id' => $chat->id, 'sender_id' => $i % 2 ? $this->me->id : $other->id, 'body' => "Hello $i", 'type' => 'text']);
            }
            return $chat;
        })->all();
    }

    private function queriesOf(callable $do): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_a_click_does_not_need_more_queries_when_there_are_more_chats_and_messages(): void
    {
        $few   = $this->chats(3);
        $page  = Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $few[0]->id);
        $small = $this->queriesOf(fn () => $page->call('closeChatView'));

        $many  = $this->chats(20, 12);
        $page  = Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $many[0]->id);
        $large = $this->queriesOf(fn () => $page->call('closeChatView')->assertSee('Hello 11'));

        $this->assertLessThanOrEqual($small + 2, $large);
        $this->assertLessThan(40, $large);
    }

    public function test_the_quick_unread_counts_follow_the_same_rule_as_before(): void
    {
        [$plain, $cleared, $read, $deleted] = $this->chats(4, 5);
        DB::table('conversation_user')->updateOrInsert(['conversation_id' => $cleared->id, 'user_id' => $this->me->id],
            ['last_seen_message_id' => Message::where('conversation_id', $cleared->id)->orderBy('id')->skip(2)->value('id')]);
        Message::where('conversation_id', $read->id)->update(['read_at' => now()]);
        Message::where('conversation_id', $deleted->id)->first()->delete();

        $group = Conversation::create(['is_group' => true, 'name' => 'Office', 'created_by' => $this->me->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $group->members()->attach([$this->me->id => ['role' => 'admin'], $plain->user_two_id => ['role' => 'member']]);
        $ids = [];
        foreach (['text', 'system', 'text', 'text'] as $type) {
            $ids[] = Message::create(['conversation_id' => $group->id, 'sender_id' => $plain->user_two_id, 'body' => 'x', 'type' => $type])->id;
        }
        DB::table('group_members')->where(['conversation_id' => $group->id, 'user_id' => $this->me->id])->update(['last_read_message_id' => $ids[0]]);

        $this->assertEquals([$plain->id => 3, $cleared->id => 1, $deleted->id => 2, $group->id => 2], Conversation::unreadCounts($this->me->id));

        foreach (User::all() as $user) {
            $before = Conversation::withParticipant($user->id)
                ->withCount(['messages as n' => fn ($q) => $q->unreadBy($user->id)->notClearedBy($user->id)])->pluck('n', 'id')->filter()->all();
            $this->assertEquals($before, Conversation::unreadCounts($user->id));
        }
    }

    public function test_searching_the_chat_list_finds_messages_but_not_cleared_ones(): void
    {
        [$found, $cleared] = $this->chats(2, 1);
        Message::where('conversation_id', $found->id)->update(['body' => 'the invoice']);
        Message::where('conversation_id', $cleared->id)->update(['body' => 'old invoice']);
        DB::table('conversation_user')->updateOrInsert(['conversation_id' => $cleared->id, 'user_id' => $this->me->id],
            ['last_seen_message_id' => Message::where('conversation_id', $cleared->id)->max('id')]);
        // Someone else's chat
        $this->assertSame([$found->id], Conversation::withText($this->me->id, '%invoice%'));
        $this->assertSame([], Conversation::withText(User::factory()->create()->id, '%invoice%'));

        $page = Livewire::actingAs($this->me)->test(Chat::class)->set('conversationSearch', 'invoice');
        $this->assertSame([$found->id], array_map(fn ($c) => $c->id, $page->get('conversations')));
    }

    /** Sends calls the way the browser does. */
    private function send($page, array $calls, array $updates = [])
    {
        return $this->actingAs($this->me)->withHeaders(['X-Livewire' => '1'])->postJson(app('livewire')->getUpdateUri(), [
            '_token'     => csrf_token(),
            'components' => [['snapshot' => json_encode($page->snapshot), 'updates' => $updates ?: (object) [],
                'calls' => array_map(fn ($c) => ['method' => $c[0], 'params' => $c[1], 'metadata' => (object) []], $calls)]],
        ])->assertOk()->json('components.0.effects.html');
    }

    public function test_typing_does_not_draw_the_page_again_unless_something_else_happened(): void
    {
        [$chat] = $this->chats(1);
        $page = Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $chat->id);

        $this->assertNull($this->send($page, [['broadcastTyping', [true]]]));
        $this->assertNull($this->send($page, [['broadcastTyping', [true]]], ['body' => 'hel']));
        $this->assertNull($this->send($page, [['markIncomingDelivered', []]]));
        $this->assertNotNull($this->send($page, [['closeChatView', []]]));
        $this->assertNotNull($this->send($page, [['refreshSidebarForConv', [$chat->id]], ['markIncomingDelivered', []]]));
    }
}
