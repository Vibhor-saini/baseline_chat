<?php

namespace Tests\Feature;

use App\Events\ConversationUpdated;
use App\Events\MessageDeleted;
use App\Events\MessageDelivered;
use App\Events\MessageEdited;
use App\Events\MessageRead;
use App\Events\MessageSent;
use App\Events\UserTyping;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class GroupChatTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;
    private User $ravi;
    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('public');
        Storage::fake('local');

        $this->me       = $this->user('Me');
        $this->asha     = $this->user('Asha');
        $this->ravi     = $this->user('Ravi');
        $this->stranger = $this->user('Stranger');
        $this->chat($this->me, $this->asha);
        $this->chat($this->ravi, $this->me);
    }

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function chat(User $a, User $b, string $status = 'accepted'): Conversation
    {
        return Conversation::create([
            'user_one_id' => $a->id, 'user_two_id' => $b->id, 'status' => $status, 'last_message_at' => now(),
        ]);
    }

    private function group(string $name = 'Office Group'): Conversation
    {
        $group = Conversation::create([
            'is_group' => true, 'name' => $name, 'created_by' => $this->me->id,
            'status' => 'accepted', 'last_message_at' => now(),
        ])->fresh();
        $group->members()->attach([
            $this->me->id => ['role' => 'admin'], $this->asha->id => ['role' => 'member'], $this->ravi->id => ['role' => 'member'],
        ]);
        return $group;
    }

    private function message(Conversation $chat, User $from, string $body = 'hi', array $more = []): Message
    {
        return Message::create($more + [
            'conversation_id' => $chat->id, 'sender_id' => $from->id, 'body' => $body, 'type' => 'text',
        ]);
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('photo.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        ));
    }

    private function channels($event): array
    {
        return array_map(fn ($c) => str_replace('private-', '', $c->name), $event->broadcastOn());
    }

    /* ── Making a group ──────────────────────────────────────────────── */

    public function test_anyone_can_make_a_group_with_a_name_and_photo(): void
    {
        Event::fake([ConversationUpdated::class]);

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('openGroupModal')
            ->assertSee('New group')->assertSee('Asha')->assertSee('Ravi')
            ->set('groupName', "  Office \n Group ")
            ->set('groupPhoto', $this->png())->assertHasNoErrors()
            ->set('groupPeople', [(string) $this->asha->id, (string) $this->ravi->id])
            ->call('createGroup')
            ->assertHasNoErrors()
            ->assertSet('showGroupModal', false)
            ->assertSee('Office Group')
            ->assertSee('3 members');

        $group = Conversation::where('is_group', true)->sole();
        $this->assertSame('Office Group', $group->name);
        Storage::disk('public')->assertExists($group->photo);
        $this->assertSame(
            [$this->me->id => 'admin', $this->asha->id => 'member', $this->ravi->id => 'member'],
            $group->members()->orderBy('users.id')->get()->mapWithKeys(fn ($m) => [$m->id => $m->pivot->role])->all()
        );
        Event::assertDispatchedTimes(ConversationUpdated::class, 2);
    }

    public function test_a_group_needs_a_name_and_two_other_people(): void
    {
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('openGroupModal')
            ->set('groupPeople', [$this->asha->id, $this->ravi->id])
            ->call('createGroup')->assertHasErrors('groupName')
            ->set('groupName', 'Two')
            ->set('groupPeople', [$this->asha->id, $this->asha->id, $this->me->id, 'x'])
            ->call('createGroup')->assertHasErrors('groupPeople')
            ->set('groupPeople', [$this->asha->id])
            ->call('createGroup')->assertHasErrors('groupPeople');

        $this->assertSame(0, Conversation::where('is_group', true)->count());
    }

    public function test_only_accepted_unblocked_active_contacts_can_be_added(): void
    {
        $pending   = $this->user('Pending');   $this->chat($this->me, $pending, 'pending');
        $suspended = $this->user('Suspended'); $this->chat($this->me, $suspended);
        $suspended->forceFill(['account_status' => 'suspended'])->save();
        $blocker   = $this->user('Blocker');   $this->chat($this->me, $blocker);
        DB::table('user_blocks')->insert(['blocker_id' => $blocker->id, 'blocked_id' => $this->me->id]);

        foreach ([$this->stranger, $pending, $suspended, $blocker] as $notAllowed) {
            Livewire::actingAs($this->me)->test(Chat::class)
                ->call('openGroupModal')
                ->set('groupName', 'Nope')
                ->set('groupPeople', [$this->asha->id, $this->ravi->id, $notAllowed->id])
                ->call('createGroup')
                ->assertHasErrors('groupPeople');
        }
        $this->assertSame(0, Conversation::where('is_group', true)->count());
    }

    public function test_sharing_a_group_does_not_make_two_people_contacts(): void
    {
        $this->group();   // Asha and Ravi are both in it but have no chat

        $names = Livewire::actingAs($this->asha)->test(Chat::class)->instance()->groupContacts();
        $this->assertSame(['Me'], array_map(fn ($u) => $u->name, $names));
    }

    public function test_a_group_has_at_most_fifty_people(): void
    {
        $ids = [];
        for ($i = 0; $i < 50; $i++) {
            $u = $this->user("P$i");
            $this->chat($this->me, $u);
            $ids[] = $u->id;
        }

        Livewire::actingAs($this->me)->test(Chat::class)
            ->set('groupName', 'Big')->set('groupPeople', $ids)
            ->call('createGroup')->assertHasErrors('groupPeople')
            ->set('groupPeople', array_slice($ids, 0, 49))
            ->call('createGroup')->assertHasNoErrors();

        $this->assertSame(50, DB::table('group_members')->count());
    }

    public function test_a_wrong_photo_type_is_refused(): void
    {
        Livewire::actingAs($this->me)->test(Chat::class)
            ->set('groupPhoto', UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 x'))
            ->assertHasErrors('groupPhoto')->assertSet('groupPhoto', null);
    }

    /* ── Sending ─────────────────────────────────────────────────────── */

    public function test_a_message_reaches_every_member(): void
    {
        Event::fake([MessageSent::class]);
        $group = $this->group();

        Livewire::actingAs($this->asha)->test(Chat::class)
            ->call('selectConversation', $group->id)
            ->set('body', 'Hello all')->call('sendMessage')
            ->assertSee('Hello all');

        Event::assertDispatchedTimes(MessageSent::class, 1);
        Event::assertDispatched(MessageSent::class, function ($e) use ($group) {
            $data = $e->broadcastWith()['message'];
            $this->assertEqualsCanonicalizing(
                ["chat.{$group->id}", "user.{$this->me->id}", "user.{$this->ravi->id}"], $this->channels($e));
            $this->assertSame('Office Group', $data['group']['name']);
            $this->assertSame('Asha', $data['sender']['name']);
            return $data['recipient_muted'] === false;
        });
    }

    public function test_a_member_who_muted_the_group_gets_a_silent_copy(): void
    {
        $group = $this->group();
        Livewire::actingAs($this->ravi)->test(Chat::class)->call('muteConversation', $group->id, 'always');

        Event::fake([MessageSent::class]);
        MessageSent::announce($this->message($group, $this->asha));

        $sent = Event::dispatched(MessageSent::class)->map(fn ($args) => [
            $this->channels($args[0]), $args[0]->broadcastWith()['message']['recipient_muted'],
        ])->values()->all();

        $this->assertSame([
            [["chat.{$group->id}", "user.{$this->me->id}"], false],
            [["user.{$this->ravi->id}"], true],
        ], $sent);
    }

    public function test_a_one_to_one_message_still_goes_only_to_the_other_person(): void
    {
        Event::fake([MessageSent::class]);
        $chat = $this->chat($this->asha, $this->ravi);
        MessageSent::announce($this->message($chat, $this->asha));

        Event::assertDispatched(MessageSent::class, fn ($e) => $this->channels($e) === ["chat.{$chat->id}", "user.{$this->ravi->id}"]
            && $e->broadcastWith()['message']['group'] === null);
    }

    public function test_editing_and_deleting_reach_every_member(): void
    {
        Event::fake([MessageEdited::class, MessageDeleted::class]);
        $group = $this->group();
        $msg   = $this->message($group, $this->me, 'first');

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $group->id)
            ->call('startEdit', $msg->id)->set('editBody', 'second')->call('updateMessage')
            ->call('deleteMessage', $msg->id);

        $to = ["chat.{$group->id}", "user.{$this->asha->id}", "user.{$this->ravi->id}"];
        Event::assertDispatched(MessageEdited::class, fn ($e) => $this->channels($e) === $to);
        Event::assertDispatched(MessageDeleted::class, fn ($e) => $this->channels($e) === $to);
    }

    /* ── Unread ──────────────────────────────────────────────────────── */

    public function test_unread_is_counted_for_each_member_separately(): void
    {
        Event::fake([MessageRead::class, MessageDelivered::class]);
        $group = $this->group();
        $this->message($group, $this->asha, 'one');
        $this->message($group, $this->asha, 'two');

        $count = fn (User $u) => Livewire::actingAs($u)->test(Chat::class)->get('unreadCounts')[$group->id];
        $this->assertSame([2, 2, 0], [$count($this->me), $count($this->ravi), $count($this->asha)]);

        Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $group->id);

        $this->assertSame([0, 2], [$count($this->me), $count($this->ravi)]);
        $this->assertNull(Message::first()->read_at);
        $this->assertSame('sent', Message::first()->deliveryStatus());
        Event::assertNotDispatched(MessageRead::class);
        Event::assertNotDispatched(MessageDelivered::class);
    }

    public function test_a_message_arriving_in_the_open_group_is_read_at_once(): void
    {
        $group = $this->group();
        $page  = Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $group->id);
        $msg   = $this->message($group, $this->asha, 'live one');

        $page->call('appendMessage', ['id' => $msg->id, 'conversation_id' => $group->id])
            ->assertSee('live one')->assertSee('Asha')
            ->call('loadConversations');

        $this->assertSame(0, $page->get('unreadCounts')[$group->id]);
        $this->assertNull($msg->fresh()->read_at);
        $this->assertNull($msg->fresh()->delivered_at);
    }

    public function test_mark_as_unread_brings_back_one_unread_message(): void
    {
        $group = $this->group();
        $this->message($group, $this->asha);
        $this->message($group, $this->ravi);
        $this->message($group, $this->me);

        $page = Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $group->id)->call('markAsUnread', $group->id);

        $this->assertSame(1, $page->get('unreadCounts')[$group->id]);
    }

    /* ── Sidebar and header ──────────────────────────────────────────── */

    public function test_the_sidebar_shows_the_group_with_who_wrote_last(): void
    {
        $group = $this->group();
        $this->message($group, $this->asha, 'lunch?');

        $page = Livewire::actingAs($this->me)->test(Chat::class);
        $this->assertMatchesRegularExpression('/Asha:\s+lunch\?/', strip_tags($page->html()));
        $this->assertStringNotContainsString('Block Office Group', $page->html());
        $this->assertStringContainsString('Block Asha', $page->html());

        $page->set('conversationSearch', 'office')->assertSee('Office Group');
        $page->set('conversationSearch', 'zzz')->assertDontSee('Office Group');
    }

    /* ── Everything one-to-one chats can do ──────────────────────────── */

    public function test_message_and_chat_features_work_in_a_group(): void
    {
        $group = $this->group();
        $msg   = $this->message($group, $this->asha, 'findme text');

        $page = Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $group->id)
            ->call('toggleReaction', $msg->id, '👍')
            ->call('pinMessage', $msg->id)
            ->call('toggleStar', $msg->id)
            ->call('setReply', $msg->id)->set('body', 'a reply')->call('sendMessage')
            ->set('msgSearch', 'findme')
            ->set('body', 'half typed')->call('saveDraft')
            ->call('toggleFavorite', $group->id)
            ->call('archiveConversation', $group->id);

        $this->assertSame(1, $msg->reactions()->count());
        $this->assertSame($msg->id, $group->fresh()->pinned_message_id);
        $this->assertSame($msg->id, Message::latest('id')->first()->reply_to_id);
        $this->assertCount(1, $page->get('msgSearchResults'));
        $this->assertSame([$group->id], $page->get('archivedConvIds'));
        $this->assertSame('half typed', DB::table('conversation_user')->where('user_id', $this->me->id)->value('draft'));

        $page->call('openStarred')->assertSee('in group Office Group');
    }

    public function test_messages_can_be_forwarded_into_a_group(): void
    {
        $group = $this->group();
        $from  = Conversation::where('user_two_id', $this->asha->id)->first();
        $msg   = $this->message($from, $this->asha, 'pass it on');

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('openForwardModal', $msg->id)
            ->set('forwardSearch', 'offi')->assertSee('Office Group')
            ->call('selectForwardTarget', $group->id)
            ->call('forwardTo', $group->id);

        $this->assertSame($msg->id, $group->messages()->sole()->forwarded_from_id);
    }

    public function test_deleting_a_group_chat_hides_it_only_for_me_until_a_new_message(): void
    {
        $group = $this->group();
        $this->message($group, $this->asha, 'old words');
        Livewire::actingAs($this->me)->test(Chat::class)->call('deleteConversation', $group->id)->assertDontSee('Office Group');
        Livewire::actingAs($this->ravi)->test(Chat::class)->assertSee('Office Group');

        Livewire::actingAs($this->asha)->test(Chat::class)
            ->call('selectConversation', $group->id)->set('body', 'new words')->call('sendMessage');

        $page = Livewire::actingAs($this->me)->test(Chat::class)->assertSee('Office Group');
        $this->assertSame(1, $page->get('unreadCounts')[$group->id]);
        $page->call('selectConversation', $group->id)->assertSee('new words')->assertDontSee('old words');
    }

    public function test_the_group_can_be_exported_by_a_member(): void
    {
        $group = $this->group();
        $this->message($group, $this->asha, 'for the record');

        $text = $this->actingAs($this->me)->get(route('chat.export', $group->id))->assertOk()->streamedContent();
        $this->assertStringContainsString('Group Office Group', $text);
        $this->assertStringContainsString('Members: Asha, Me, Ravi', $text);
        $this->assertStringContainsString('Asha: for the record', $text);
    }

    public function test_a_block_between_two_members_does_not_stop_the_group(): void
    {
        $group = $this->group();
        DB::table('user_blocks')->insert(['blocker_id' => $this->asha->id, 'blocked_id' => $this->me->id]);

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $group->id)->assertDontSee("You can't send messages")
            ->set('body', 'still here')->call('sendMessage');

        $this->assertSame(1, $group->messages()->count());
    }

    public function test_message_info_and_typing_stay_off_in_groups(): void
    {
        Event::fake([UserTyping::class]);
        $group = $this->group();
        $msg   = $this->message($group, $this->me);

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $group->id)
            ->call('showMessageInfo', $msg->id)->assertSet('messageInfo', [])
            ->call('broadcastTyping', true);

        Event::assertNotDispatched(UserTyping::class);
    }

    /* ── Who can see it ──────────────────────────────────────────────── */

    public function test_someone_outside_cannot_open_the_group(): void
    {
        $group = $this->group();
        Livewire::actingAs($this->stranger)->test(Chat::class)
            ->assertDontSee('Office Group')
            ->call('selectConversation', $group->id)->assertStatus(403);
    }

    public function test_someone_outside_cannot_act_on_the_group(): void
    {
        $group = $this->group();
        $msg   = $this->message($group, $this->asha, 'secret');

        Livewire::actingAs($this->stranger)->test(Chat::class)
            ->call('toggleStar', $msg->id)
            ->call('muteConversation', $group->id, 'always')
            ->call('archiveConversation', $group->id)
            ->call('deleteConversation', $group->id)
            ->call('openForwardModal', $msg->id)->assertStatus(403);

        $this->assertSame(0, DB::table('conversation_user')->where('user_id', $this->stranger->id)->count());
        $this->assertSame(0, DB::table('starred_messages')->count());
    }

    public function test_someone_outside_cannot_export_or_listen(): void
    {
        $group = $this->group();
        $this->actingAs($this->stranger)->get(route('chat.export', $group->id))->assertNotFound();

        $join = \Illuminate\Support\Facades\Broadcast::getChannels()['chat.{conversationId}'];
        $this->assertFalse($join($this->stranger, $group->id));
        $this->assertTrue($join($this->ravi, $group->id));
    }

    private function groupPhotoMessage(): Message
    {
        $group = $this->group();
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $group->id)
            ->set('incoming', $this->png())->call('sendMessage')->assertHasNoErrors();

        return $group->messages()->sole();
    }

    public function test_group_files_are_kept_out_of_the_public_folder_and_open_for_members(): void
    {
        $msg = $this->groupPhotoMessage();
        $this->assertSame([], Storage::disk('public')->allFiles('chat-files'));
        Storage::disk('local')->assertExists($msg->file_path);
        $this->assertSame(route('chat.file', $msg->id), $msg->fileUrl());

        $this->actingAs($this->ravi)->get($msg->fileUrl())->assertOk()->assertHeader('content-type', 'image/png');
    }

    public function test_group_files_do_not_open_for_someone_outside(): void
    {
        $msg = $this->groupPhotoMessage();
        $this->actingAs($this->stranger)->get($msg->fileUrl())->assertNotFound();
    }

    public function test_deleting_a_group_photo_removes_the_file(): void
    {
        $msg = $this->groupPhotoMessage();
        Livewire::actingAs($this->me)->test(Chat::class)->call('deleteMessage', $msg->id);

        Storage::disk('local')->assertMissing($msg->file_path);
        $this->actingAs($this->me)->get(route('chat.file', $msg->id))->assertNotFound();
    }
}
