<?php

namespace Tests\Feature;

use App\Events\MessageSent;
use App\Events\ThreadChanged;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ThreadFollower;
use App\Models\ThreadReply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class ThreadTest extends TestCase
{
    use RefreshDatabase;

    private User $asha;
    private User $ravi;
    private User $meena;
    private User $kabir;
    private Conversation $group;
    private Message $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-12-31 12:00');
        Event::fake([ThreadChanged::class, MessageSent::class]);

        [$this->asha, $this->ravi, $this->meena, $this->kabir] = array_map(
            fn ($name) => User::factory()->create(['name' => $name, 'account_status' => 'active']), ['Asha', 'Ravi', 'Meena', 'Kabir']);
        $this->group = Conversation::create(['is_group' => true, 'name' => 'Office', 'created_by' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $this->group->members()->attach([$this->asha->id => ['role' => 'admin'], $this->ravi->id => ['role' => 'member'],
            $this->meena->id => ['role' => 'member'], $this->kabir->id => ['role' => 'member']]);
        $this->root = Message::create(['conversation_id' => $this->group->id, 'sender_id' => $this->asha->id, 'body' => 'Where do we eat?', 'type' => 'text']);
    }

    private function page(User $user)
    {
        return Livewire::actingAs($user)->test(Chat::class)->call('selectConversation', $this->group->id);
    }

    private function thread(User $user)
    {
        return $this->page($user)->call('openThread', $this->root->id);
    }

    /** What each person got live: name => payload. */
    private function told(): array
    {
        $told = [];
        foreach (Event::dispatched(ThreadChanged::class) as [$event]) {
            foreach ($event->broadcastOn() as $channel) {
                $told[User::find((int) str_replace('private-user.', '', $channel->name))->name] = $event->broadcastWith();
            }
        }
        return $told;
    }

    public function test_an_answer_stays_out_of_the_main_chat(): void
    {
        $before = $this->group->fresh()->last_message_at;
        $this->travel(5)->minutes();

        $this->thread($this->ravi)->assertSee('No replies yet')
            ->call('sendThreadReply', "  The new <b>place</b>\nnext door ")->assertReturned(true)
            ->assertSeeHtml('The new &lt;b&gt;place&lt;/b&gt;')->assertSee('1 reply');

        $this->assertSame("The new <b>place</b>\nnext door", ThreadReply::sole()->body);
        $this->assertSame(1, Message::count());
        $this->assertEquals($before, $this->group->fresh()->last_message_at);
        Event::assertNotDispatched(MessageSent::class);

        // Others see only the line under the message until they open it
        $this->page($this->meena)->assertSee('1 reply')->assertDontSee('next door')
            ->call('openThread', $this->root->id)->assertSee('next door')
            ->call('closeThread')->assertDontSee('next door');
    }

    public function test_only_people_in_the_thread_are_notified(): void
    {
        $this->thread($this->ravi)->call('sendThreadReply', 'Pizza? @Meena');

        $told = $this->told();
        $this->assertEqualsCanonicalizing(['Asha', 'Meena', 'Kabir'], array_keys($told));
        $this->assertSame('Pizza? @Meena', $told['Asha']['text']);
        $this->assertSame('Pizza? @Meena', $told['Meena']['text']);
        $this->assertSame(['conversationId' => $this->group->id, 'messageId' => $this->root->id, 'follows' => false], $told['Kabir']);
    }

    public function test_muted_people_are_told_only_when_they_are_mentioned(): void
    {
        DB::table('conversation_user')->updateOrInsert(['conversation_id' => $this->group->id, 'user_id' => $this->asha->id], ['muted_until' => now()->addDay()]);
        $page = $this->thread($this->ravi)->call('sendThreadReply', 'Pizza?');
        $this->assertTrue($this->told()['Asha']['follows']);
        $this->assertArrayNotHasKey('text', $this->told()['Asha']);

        $page->call('sendThreadReply', 'Ok @Asha?');
        $this->assertSame('Ok @Asha?', $this->told()['Asha']['text']);
    }

    public function test_new_answers_are_counted_until_the_thread_is_opened(): void
    {
        $this->thread($this->ravi)->call('sendThreadReply', 'Pizza?')->assertSet('newThreads', 0);

        $page = $this->page($this->asha)->assertSet('newThreads', 1)->assertSeeHtml('thread-line--new');
        $page->call('openThread', $this->root->id)->assertSet('newThreads', 0)->assertDontSeeHtml('thread-line--new');
        $this->page($this->kabir)->assertSet('newThreads', 0);

        // While it is open, a new answer counts as read
        ThreadReply::create(['message_id' => $this->root->id, 'sender_id' => $this->ravi->id, 'body' => 'Or dosa']);
        $this->actingAs($this->asha);
        $page->call('refreshThreads')->assertSee('Or dosa')->assertSet('newThreads', 0);
    }

    public function test_following_can_be_turned_off(): void
    {
        $ravi = $this->thread($this->ravi)->call('sendThreadReply', 'Pizza?');
        $this->thread($this->asha)->call('toggleThreadFollow');

        $this->actingAs($this->ravi);
        $ravi->call('sendThreadReply', 'Anybody?');
        $this->assertFalse($this->told()['Asha']['follows']);
        $this->page($this->asha)->assertSet('newThreads', 0);

        // Being named brings them back
        $this->actingAs($this->ravi);
        $ravi->call('sendThreadReply', '@Asha hello');
        $this->assertTrue($this->told()['Asha']['follows']);
        $this->page($this->asha)->assertSet('newThreads', 1);

        // Kabir can follow without writing
        $this->thread($this->kabir)->call('toggleThreadFollow');
        $this->assertTrue(ThreadFollower::where('user_id', $this->kabir->id)->sole()->following);
    }

    public function test_the_threads_screen_lists_mine_and_opens_them(): void
    {
        $this->thread($this->ravi)->call('sendThreadReply', 'Pizza?');

        $page = Livewire::actingAs($this->asha)->test(Chat::class)->call('openThreads')
            ->assertSee('Where do we eat?')->assertSee('Ravi: Pizza?');
        $page->call('openThreadOf', $this->root->id)
            ->assertSet('selectedConversationId', $this->group->id)->assertSet('threadId', $this->root->id)->assertSet('activeScreen', 'chat');
        Livewire::actingAs($this->kabir)->test(Chat::class)->call('openThreads')->assertSee('No threads yet');

        $this->actingAs($this->asha)->get('/chat?thread=' . $this->root->id)->assertOk()->assertSee('threadPanel', false);
    }

    public function test_people_outside_the_group_and_private_chats_have_no_thread(): void
    {
        $ravi = $this->thread($this->ravi)->call('sendThreadReply', 'Pizza?');

        // Removed from the group while the thread was open
        $this->group->members()->detach($this->ravi->id);
        $ravi->call('sendThreadReply', 'Still here')->assertReturned(false)->call('refreshThreads')->assertSet('newThreads', 0);
        $this->assertSame(1, ThreadReply::count());

        $other = User::factory()->create(['account_status' => 'active']);
        Livewire::actingAs($other)->test(Chat::class)->call('openThreadOf', $this->root->id)
            ->assertSet('threadId', null)->assertDontSee('Pizza?');

        $chat    = Conversation::create(['user_one_id' => $this->asha->id, 'user_two_id' => $this->meena->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $private = Message::create(['conversation_id' => $chat->id, 'sender_id' => $this->meena->id, 'body' => 'Hi', 'type' => 'text']);
        Livewire::actingAs($this->asha)->test(Chat::class)->call('selectConversation', $chat->id)
            ->assertDontSee('Reply in thread')->call('openThread', $private->id)->assertSet('threadId', null);
    }

    public function test_group_rules_apply_in_a_thread(): void
    {
        $this->group->forceFill(['admins_only' => true])->save();
        $this->thread($this->ravi)->assertDontSee('Reply in thread…')
            ->call('sendThreadReply', 'Pizza?')->assertReturned(false)->assertDispatched('drop-send-error');
        $this->thread($this->asha)->call('sendThreadReply', 'I decide')->assertReturned(true)
            ->call('sendThreadReply', str_repeat('a', 5001))->assertReturned(false);
        $this->assertSame(1, ThreadReply::count());
    }

    public function test_who_can_delete_an_answer(): void
    {
        $this->thread($this->ravi)->call('sendThreadReply', 'Pizza?');
        $first = ThreadReply::sole();

        $this->thread($this->meena)->call('deleteThreadReply', $first->id)->assertForbidden();

        $this->thread($this->asha)->call('deleteThreadReply', $first->id)->assertDontSee('Pizza?')->assertSee('No replies yet');
        $this->assertSoftDeleted($first);
        $this->assertSame('Asha deleted a thread reply from Ravi', Message::where('type', 'system')->sole()->body);

        // Your own leaves no line in the group
        $ravi = $this->thread($this->ravi)->call('sendThreadReply', 'Dosa');
        $ravi->call('deleteThreadReply', ThreadReply::sole()->id);
        $this->assertSame(1, Message::where('type', 'system')->count());
    }

    public function test_a_deleted_message_keeps_its_thread_but_takes_no_more_answers(): void
    {
        $this->thread($this->ravi)->call('sendThreadReply', 'Pizza?');
        $this->root->delete();

        $this->thread($this->meena)->assertSet('threadId', $this->root->id)->assertSee('Pizza?')
            ->assertDontSee('Where do we eat?')
            ->call('sendThreadReply', 'Yes')->assertReturned(false);

        ThreadReply::query()->delete();
        $this->thread($this->meena)->assertSet('threadId', null);
    }

    public function test_long_threads_load_in_parts_and_cleared_chats_hide_them(): void
    {
        foreach (range(1, 55) as $i) ThreadReply::create(['message_id' => $this->root->id, 'sender_id' => $this->ravi->id, 'body' => "Answer no. $i."]);
        ThreadFollower::start($this->root->id, $this->asha->id, 0);

        $this->thread($this->asha)->assertSee('55 replies')->assertDontSee('Answer no. 5.')->assertSee('Answer no. 6.')
            ->call('showOlderReplies')->assertSee('Answer no. 5.');

        DB::table('conversation_user')->updateOrInsert(['conversation_id' => $this->group->id, 'user_id' => $this->asha->id], ['last_seen_message_id' => $this->root->id]);
        $this->thread($this->asha)->assertSet('threadId', null)->call('openThreads')->assertSee('No threads yet');
    }

    public function test_the_export_has_the_answers_under_their_message(): void
    {
        $this->thread($this->ravi)->call('sendThreadReply', 'Pizza?');

        $url  = collect(app('router')->getRoutes())->first(fn ($r) => str_contains($r->getActionName(), 'ChatExportController'));
        $text = $this->actingAs($this->asha)->get(route($url->getName(), $this->group->id))->assertOk()->streamedContent();
        $this->assertStringContainsString("Where do we eat?\r\n    ↳ [31/12/2026, 12:00 PM] Ravi: Pizza?", $text);
    }
}
