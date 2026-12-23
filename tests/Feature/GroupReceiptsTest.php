<?php

namespace Tests\Feature;

use App\Events\ConversationUpdated;
use App\Events\GroupReceiptsUpdated;
use App\Events\MessageDeleted;
use App\Events\MessageSent;
use App\Events\UserTyping;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReceipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

/** Group ticks, message info, typing, mentions, and admins deleting messages. */
class GroupReceiptsTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;
    private User $ravi;
    private Conversation $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->me    = $this->user('Me');
        $this->asha  = $this->user('Asha');
        $this->ravi  = $this->user('Ravi');
        $this->group = $this->group();
    }

    private function user(string $name, array $more = []): User
    {
        return User::create($more + [
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    /** I am the admin; Asha and Ravi are members. */
    private function group(): Conversation
    {
        $group = Conversation::create([
            'is_group' => true, 'name' => 'Office Group', 'created_by' => $this->me->id,
            'status' => 'accepted', 'last_message_at' => now(),
        ])->fresh();
        $group->members()->attach([
            $this->me->id => ['role' => 'admin'], $this->asha->id => ['role' => 'member'], $this->ravi->id => ['role' => 'member'],
        ]);
        return $group;
    }

    private function message(User $from, string $body = 'hi', array $more = []): Message
    {
        return Message::create($more + [
            'conversation_id' => $this->group->id, 'sender_id' => $from->id, 'body' => $body, 'type' => 'text',
        ]);
    }

    private function page(User $user)
    {
        return Livewire::actingAs($user)->test(Chat::class);
    }

    private function open(User $user)
    {
        return $this->page($user)->call('selectConversation', $this->group->id);
    }

    private function tick(Message $message): ?string
    {
        return MessageReceipt::statuses([$message->id])[$message->id] ?? null;
    }

    private function channels($event): array
    {
        return array_map(fn ($c) => str_replace('private-', '', $c->name), $event->broadcastOn());
    }

    /* ── Ticks ───────────────────────────────────────────────────────── */

    public function test_ticks_wait_for_everyone(): void
    {
        $msg = $this->message($this->me);
        $this->assertSame('sent', $this->tick($msg));

        $this->page($this->asha)->call('markIncomingDelivered');
        $this->assertSame('sent', $this->tick($msg));
        $this->page($this->ravi)->call('markIncomingDelivered');
        $this->assertSame('delivered', $this->tick($msg));

        $this->open($this->asha);
        $this->assertSame('delivered', $this->tick($msg));
        $this->open($this->ravi);
        $this->assertSame('read', $this->tick($msg));

        // Seen in the chat and in the chat list
        $this->assertSame(2, substr_count($this->open($this->me)->html(), 'aria-label="Read"'));
    }

    public function test_the_open_page_shows_new_ticks_and_only_senders_are_told(): void
    {
        $msg  = $this->message($this->me);
        $page = $this->open($this->me)->assertDontSeeHtml('aria-label="Read"');

        Event::fake([GroupReceiptsUpdated::class]);
        $this->open($this->asha);
        $this->open($this->ravi);
        Event::assertDispatchedTimes(GroupReceiptsUpdated::class, 2);
        Event::assertDispatched(GroupReceiptsUpdated::class, fn ($e) => $this->channels($e) === ['user.' . $this->me->id]);

        $this->actingAs($this->me);
        $page->call('refreshGroupTicks', $this->group->id)->assertSeeHtml('aria-label="Read"');

        // Opening again changes nothing, so nobody is told again
        $this->open($this->ravi);
        Event::assertDispatchedTimes(GroupReceiptsUpdated::class, 2);
        $this->assertSame('read', $this->tick($msg));
    }

    public function test_a_message_that_arrives_in_the_open_chat_is_read(): void
    {
        $page = $this->open($this->asha);
        $msg  = $this->message($this->me);
        $page->call('appendMessage', ['id' => $msg->id, 'conversation_id' => $this->group->id]);

        $this->assertNotNull(DB::table('message_receipts')->where('user_id', $this->asha->id)->value('read_at'));
        $this->assertNull(DB::table('message_receipts')->where('user_id', $this->ravi->id)->value('delivered_at'));
    }

    public function test_read_receipts_off_keeps_the_tick_grey(): void
    {
        $this->ravi->update(['show_read_receipts' => false]);
        $msg = $this->message($this->me);

        Event::fake([GroupReceiptsUpdated::class]);
        $this->page($this->ravi)->call('markIncomingDelivered');
        Event::assertDispatchedTimes(GroupReceiptsUpdated::class, 1);
        $this->open($this->ravi);
        Event::assertDispatchedTimes(GroupReceiptsUpdated::class, 1);   // reading is not announced
        $this->open($this->asha);

        $this->assertSame('delivered', $this->tick($msg));
        $info = $this->open($this->me)->call('showMessageInfo', $msg->id)
            ->assertSee('Read receipts are off')->get('messageInfo')['group'];
        $this->assertSame(['Asha'], array_column($info['read'], 'name'));
        $this->assertSame(['Ravi'], array_column($info['delivered'], 'name'));

        // Mine off: I can't see who read either
        $this->me->update(['show_read_receipts' => false]);
        $second = $this->message($this->me);
        $this->open($this->asha);
        $info = $this->open($this->me->fresh())->call('showMessageInfo', $second->id)
            ->assertSee('Your read receipts are off')->get('messageInfo')['group'];
        $this->assertSame([], $info['read']);
    }

    public function test_people_who_leave_join_later_or_cannot_sign_in_are_not_waited_for(): void
    {
        $gone = $this->user('Gone', ['account_status' => 'suspended']);
        $this->group->members()->attach($gone->id, ['role' => 'member']);
        $msg = $this->message($this->me);
        $this->open($this->asha);
        $this->assertSame('sent', $this->tick($msg));

        $this->group->removeMember($this->ravi->id);
        $this->assertSame('read', $this->tick($msg));

        $this->group->members()->attach($this->user('Late')->id, ['role' => 'member']);
        $this->assertSame('read', $this->tick($msg));
    }

    public function test_mark_as_unread_does_not_tell_senders_about_unread_messages(): void
    {
        $first = $this->message($this->me, 'one');
        $this->message($this->me, 'two');
        $this->page($this->asha)->call('markAsUnread', $this->group->id);

        $this->assertNull(DB::table('message_receipts')->where('message_id', $first->id)->where('user_id', $this->asha->id)->value('read_at'));
    }

    public function test_one_to_one_chats_and_system_lines_have_no_receipts(): void
    {
        $chat = Conversation::create([
            'user_one_id' => $this->me->id, 'user_two_id' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);
        Message::create(['conversation_id' => $chat->id, 'sender_id' => $this->me->id, 'body' => 'hi', 'type' => 'text']);
        $this->group->addSystemLine('Me added Asha', $this->me->id);

        $this->assertSame(0, DB::table('message_receipts')->count());
    }

    /* ── Message info ────────────────────────────────────────────────── */

    public function test_message_info_lists_each_person_and_updates(): void
    {
        $msg = $this->message($this->me, 'Lunch?');
        $this->travelTo(now()->setTime(15, 45));
        $this->open($this->asha);

        $page = $this->open($this->me)->call('showMessageInfo', $msg->id)
            ->assertSeeInOrder(['Message info', 'Lunch?', 'Read by', 'Asha', 'Today, 3:45 PM', 'Not delivered yet', 'Ravi']);

        $this->travelTo(now()->setTime(16, 10));
        $this->open($this->ravi);
        $this->actingAs($this->me);
        $page->call('refreshGroupTicks', $this->group->id)
            ->assertSee('Today, 4:10 PM')->assertDontSee('Not delivered yet');
    }

    public function test_message_info_is_only_for_my_own_messages(): void
    {
        $theirs = $this->message($this->asha);
        $old    = $this->message($this->me);
        DB::table('message_receipts')->where('message_id', $old->id)->delete();   // sent before receipts

        $this->open($this->me)
            ->call('showMessageInfo', $theirs->id)->assertSet('messageInfo', [])
            ->call('showMessageInfo', $old->id)->assertSee('no read details');
    }

    /* ── Typing ──────────────────────────────────────────────────────── */

    public function test_typing_goes_to_everyone_else_with_the_name(): void
    {
        Event::fake([UserTyping::class]);
        $this->group->increment('channel_key');
        $this->open($this->asha)->call('broadcastTyping', true);

        Event::assertDispatched(UserTyping::class, function ($e) {
            $this->assertEqualsCanonicalizing(
                ['chat.' . $this->group->id . '.1', 'user.' . $this->me->id, 'user.' . $this->ravi->id],
                $this->channels($e)
            );
            return $e->broadcastWith()['userName'] === 'Asha' && $e->broadcastWith()['avatarColor'] !== '';
        });
    }

    /* ── Mentions ────────────────────────────────────────────────────── */

    public function test_a_mention_names_the_person_even_when_muted(): void
    {
        DB::table('conversation_user')->insert([
            'conversation_id' => $this->group->id, 'user_id' => $this->ravi->id, 'muted_until' => now()->addYear(),
        ]);
        Event::fake([MessageSent::class]);
        $this->open($this->me)->set('body', 'hey @ravi, ready?')->call('sendMessage');

        Event::assertDispatched(MessageSent::class, fn ($e) => $e->recipientIds === [$this->ravi->id]
            && $e->message['recipient_muted'] && $e->message['mentioned_ids'] === [$this->ravi->id]);
    }

    public function test_which_names_count_as_a_mention(): void
    {
        $people = [1 => 'Ravi', 2 => 'Ravi Kumar', 3 => 'आशा', 4 => 'A. (B)'];
        $for    = fn (string $body, array $more = []) => (new Message(['body' => $body] + $more))->mentionedIn($people);

        $this->assertSame([1], $for('@Ravi hello'));
        $this->assertSame([2], $for('hello @ravi kumar!'));
        $this->assertSame([1, 2], $for('@Ravi and @Ravi Kumar'));
        $this->assertSame([3], $for('सुनो @आशा'));
        $this->assertSame([4], $for('(@A. (B))'));
        $this->assertSame([], $for('mail me@Ravi or @Ravish'));
        $this->assertSame([], $for('@Ravi', ['forwarded_from_id' => 5]));
    }

    public function test_mentions_are_marked_and_the_text_stays_safe(): void
    {
        $evil = $this->user('<b>Eve</b> & co');
        $this->group->members()->attach($evil->id, ['role' => 'member']);
        $people = [$this->asha->id => 'Asha', $evil->id => $evil->name];

        $html = fn (string $body) => (new Message(['body' => $body]))->bodyHtml($people, $this->asha->id);
        $this->assertSame('hi <span class="msg-mention msg-mention--me">@Asha</span> &lt;i&gt;', $html('hi @Asha <i>'));
        $this->assertSame('<span class="msg-mention">@&lt;b&gt;Eve&lt;/b&gt; &amp; co</span>', $html('@<b>Eve</b> & co'));
        $this->assertStringNotContainsString('msg-mention', $html('https://site.test/@Asha'));
        $this->assertStringContainsString('href="https://site.test/?a=1&amp;b=2"', $html('https://site.test/?a=1&b=2'));

        $this->message($this->me, 'hello @Asha');
        $this->open($this->asha)->assertSeeHtml('msg-mention--me')->assertSeeHtml('id="mentionMenu"');
    }

    /* ── Admins deleting messages ────────────────────────────────────── */

    public function test_an_admin_deletes_anyones_message_and_the_group_sees_who_did(): void
    {
        $msg = $this->message($this->asha, 'oops');
        Event::fake([MessageDeleted::class, ConversationUpdated::class]);

        $this->open($this->me)->assertSeeHtml('_openDeleteConfirm(' . $msg->id . ',')
            ->call('deleteMessage', $msg->id)
            ->assertSee('Me deleted a message from Asha')->assertSee('This message was deleted')
            ->call('openGroupPanel', 'activity')->assertSee('Me deleted a message from Asha');

        $this->assertSoftDeleted($msg);
        Event::assertDispatched(MessageDeleted::class);
        Event::assertDispatchedTimes(ConversationUpdated::class, 3);   // Asha, Ravi and my other tabs
    }

    public function test_deleting_my_own_message_leaves_no_line(): void
    {
        $msg = $this->message($this->me);
        $this->open($this->me)->call('deleteMessage', $msg->id);

        $this->assertSoftDeleted($msg);
        $this->assertSame(0, $this->group->messages()->where('type', 'system')->count());
    }

    public function test_a_member_cannot_delete_other_peoples_messages(): void
    {
        $msg = $this->message($this->ravi, 'mine');
        $this->open($this->asha)->assertDontSeeHtml('_openDeleteConfirm(' . $msg->id)
            ->call('deleteMessage', $msg->id)->assertDispatched('drop-send-error');
        $this->assertNotSoftDeleted($msg);

        // Being an admin of a group says nothing about other chats
        $chat = Conversation::create([
            'user_one_id' => $this->me->id, 'user_two_id' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);
        $theirs = Message::create(['conversation_id' => $chat->id, 'sender_id' => $this->asha->id, 'body' => 'hi', 'type' => 'text']);
        $this->page($this->me)->call('deleteMessage', $theirs->id)->assertStatus(403);
        $this->assertNotSoftDeleted($theirs);
    }
}
