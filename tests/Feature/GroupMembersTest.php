<?php

namespace Tests\Feature;

use App\Events\ConversationUpdated;
use App\Events\MessageSent;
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

class GroupMembersTest extends TestCase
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

    public function test_a_group_admin_deletes_the_group_for_everyone(): void
    {
        $group = $this->group();
        $group->newInviteCode();
        $this->message($group, $this->asha, 'Old plan');
        DB::table('group_join_requests')->insert(['conversation_id' => $group->id, 'user_id' => $this->stranger->id]);

        // A member has no button for it, and can't call it either
        $asha = Livewire::actingAs($this->asha)->test(Chat::class)->call('selectConversation', $group->id)
            ->call('openGroupPanel')->assertSee('Leave group')->assertDontSee('Delete group')
            ->call('deleteGroup')->assertDispatched('drop-send-error');
        $this->assertNotNull($group->fresh());

        Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $group->id)
            ->call('openGroupPanel')->assertSee('Delete group')
            ->call('deleteGroup')->assertDispatched('group-left')
            ->assertSet('selectedConversationId', null)->assertSet('groupPanel', '')->assertDontSee('Office Group');
        $this->assertSoftDeleted('conversations', ['id' => $group->id]);
        $this->assertSame(0, DB::table('group_members')->where('conversation_id', $group->id)->count());
        $this->assertSame(0, DB::table('group_join_requests')->count());

        // Whoever has it open is told who did it; it is in no list or search any more
        $this->actingAs($this->asha);
        $asha->call('refreshConversationData')->assertDispatched('group-gone', name: 'Office Group', message: 'Me deleted the group.')
            ->assertSet('selectedConversationId', null);
        $this->actingAs($this->asha)->get('/groups')->assertOk()->assertDontSee('Office Group');
        $this->actingAs($this->asha)->get('/chat?conversation=' . $group->id)->assertOk()->assertDontSee('Old plan');
        Livewire::actingAs($this->asha)->test(Chat::class)->set('conversationSearch', 'Office')->assertDontSee('Office Group');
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

    private User $meera;

    private function open(User $as, Conversation $group)
    {
        return Livewire::actingAs($as)->test(Chat::class)->call('selectConversation', $group->id);
    }

    private function lines(Conversation $group): array
    {
        return $group->messages()->where('type', 'system')->orderBy('id')->pluck('body')->all();
    }

    private function roles(Conversation $group): array
    {
        return $group->members()->orderBy('users.id')->get()->mapWithKeys(fn ($m) => [$m->name => $m->pivot->role])->all();
    }

    private function withMeera(): User
    {
        $this->meera = $this->user('Meera');
        $this->chat($this->me, $this->meera);
        return $this->meera;
    }

    /* ── Looking ─────────────────────────────────────────────────────── */

    public function test_members_can_edit_and_add_but_only_admins_see_the_admin_controls(): void
    {
        $group = $this->group();
        $group->update(['description' => 'Daily office talk']);

        $this->open($this->me, $group)->call('openGroupPanel')
            ->assertSee('Daily office talk')->assertSee('3 members')->assertSee('Me (You)')
            ->assertSee('Edit group')->assertSee('Add people')->assertSee('Make admin')->assertSee('Leave group');

        $this->open($this->asha, $group)->call('openGroupPanel')
            ->assertSee('Daily office talk')->assertSee('Created by Me on')->assertSee('Leave group')
            ->assertSee('Edit group')->assertSee('Add people')
            ->assertDontSee('Make admin')->assertDontSee('Remove from group');
    }

    /* ── Adding ──────────────────────────────────────────────────────── */

    public function test_someone_added_gets_the_whole_old_chat(): void
    {
        $group = $this->group();
        $old   = $this->message($group, $this->asha, 'before meera');
        $old->forceFill(['pinned_at' => now()])->save();
        $this->withMeera();

        Event::fake([ConversationUpdated::class, MessageSent::class]);
        $this->open($this->me, $group)->call('openGroupPanel', 'add')
            ->assertSee('Meera')
            ->set('groupPeople', [(string) $this->meera->id])->call('addGroupPeople')
            ->assertHasNoErrors()->assertSet('groupPanel', 'view')
            ->assertSee('Me added Meera')->assertSee('4 members');

        $told = Event::dispatched(ConversationUpdated::class)->map(fn ($a) => $a[0]->userId)->sort()->values()->all();
        $this->assertSame([$this->me->id, $this->asha->id, $this->ravi->id, $this->meera->id], $told);
        Event::assertNotDispatched(MessageSent::class);   // no sound for a system line

        // Old messages are there, but not as unread
        $this->assertSame(0, Livewire::actingAs($this->meera)->test(Chat::class, ['side' => 'groups'])->get('unreadCounts')[$group->id]);
        $page = $this->open($this->meera, $group)->assertSee('Me added Meera')->assertSee('before meera');
        $this->assertSame($old->id, $page->instance()->pins[0]['id']);
        $page->set('msgSearch', 'before');
        $this->assertCount(1, $page->get('msgSearchResults'));
        $this->message($group, $this->asha, 'after meera');
        $page->call('refreshConversationData')->assertSee('after meera');
    }

    public function test_only_my_own_contacts_can_be_added(): void
    {
        $group = $this->group();
        $this->withMeera();

        $this->open($this->me, $group)->call('openGroupPanel', 'add')
            ->set('groupPeople', [$this->meera->id, $this->stranger->id])->call('addGroupPeople')
            ->assertHasErrors('groupPeople')
            ->set('groupPeople', [])->call('addGroupPeople')->assertHasErrors('groupPeople');

        $this->assertCount(3, $this->roles($group));
    }

    public function test_adding_stops_at_fifty(): void
    {
        $group = $this->group();
        for ($i = 0; $i < 46; $i++) $group->members()->attach($this->user("P$i")->id, ['role' => 'member']);
        $a = $this->withMeera();
        $b = $this->user('Kabir');
        $this->chat($this->me, $b);

        $this->open($this->me, $group)
            ->set('groupPeople', [$a->id, $b->id])->call('addGroupPeople')->assertHasErrors('groupPeople')
            ->set('groupPeople', [$a->id])->call('addGroupPeople')->assertHasNoErrors();

        $this->assertSame(50, $group->members()->count());
    }

    /* ── What members can and cannot do ──────────────────────────────── */

    public function test_any_member_can_add_people_and_edit_and_everyone_sees_who_did(): void
    {
        $group = $this->group();
        $kabir = $this->user('Kabir');
        $this->chat($this->asha, $kabir);   // Asha's contact, not the admin's

        $this->open($this->asha, $group)
            ->set('groupPeople', [$kabir->id])->call('addGroupPeople')->assertHasNoErrors()
            ->call('openGroupPanel', 'edit')->set('groupName', 'Team')->call('saveGroupInfo')->assertHasNoErrors();

        $this->assertSame('member', $this->roles($group)['Kabir']);
        $this->assertSame('Team', $group->fresh()->name);
        $this->open($this->ravi, $group)->call('openGroupPanel', 'activity')
            ->assertSee('Group activity')->assertSee('Asha added Kabir')
            ->assertSee('Asha changed the group name from “Office Group” to “Team”')->assertSee('Today, ');

        // Someone who joins later sees the earlier activity too
        $dev = $this->user('Dev');
        $this->chat($this->me, $dev);
        $this->open($this->me, $group)->set('groupPeople', [$dev->id])->call('addGroupPeople');
        $this->assertCount(3, $this->open($dev, $group)->instance()->groupActivity);
    }

    public function test_a_member_cannot_remove_people_or_choose_admins(): void
    {
        $group = $this->group();

        $this->open($this->asha, $group)
            ->call('removeGroupMember', $this->ravi->id)
            ->call('setGroupAdmin', $this->ravi->id, true)
            ->assertDispatched('drop-send-error');

        $this->assertSame(['Me' => 'admin', 'Asha' => 'member', 'Ravi' => 'member'], $this->roles($group));
        $this->assertSame([], $this->lines($group));
    }

    public function test_a_new_member_can_open_the_old_files(): void
    {
        $group = $this->group();
        $this->open($this->me, $group)->set('incoming', $this->png())->call('sendMessage')->assertHasNoErrors();
        $photo = $group->messages()->sole();
        $this->withMeera();
        $page = $this->open($this->me, $group)->set('groupPeople', [$this->meera->id])->call('addGroupPeople');

        $this->assertCount(1, $this->open($this->meera, $group)->get('conversationPhotos'));
        $this->actingAs($this->meera)->get(route('chat.file', $photo->id))->assertOk();
    }

    /* ── Removing ────────────────────────────────────────────────────── */

    public function test_a_removed_member_loses_the_group_at_once(): void
    {
        $group = $this->group();
        $mine  = $this->message($group, $this->ravi, 'ravi wrote this');
        $page  = $this->open($this->ravi, $group)->assertSee('ravi wrote this');
        $join  = \Illuminate\Support\Facades\Broadcast::getChannels();

        Event::fake([ConversationUpdated::class]);
        $this->open($this->me, $group)->call('removeGroupMember', $this->ravi->id)->assertSee('Me removed Ravi from the group');
        Event::assertDispatched(ConversationUpdated::class, fn ($e) => $e->userId === $this->ravi->id);

        // The page Ravi still has open can't send, and closes the group
        $this->actingAs($this->ravi);
        $page->set('body', 'still here?')
            ->assertDispatched('group-gone', name: 'Office Group')
            ->call('sendMessage')
            ->assertSet('selectedConversationId', null)
            ->assertDontSee('ravi wrote this')->assertDontSee('Office Group');
        $this->assertSame(0, $group->messages()->where('body', 'still here?')->count());

        $page->call('deleteMessage', $mine->id)->assertStatus(403);
        $this->assertNull($mine->fresh()->deleted_at);

        // The group moved to a channel Ravi can't join
        $this->assertSame("chat.{$group->id}.1", Conversation::channelFor($group->id));
        $this->assertFalse($join['chat.{conversationId}.{key}']($this->ravi, $group->id, 1));
        $this->assertTrue($join['chat.{conversationId}.{key}']($this->asha, $group->id, 1));
    }

    public function test_messages_use_the_new_channel_after_someone_is_removed(): void
    {
        $group = $this->group();
        $group->removeMember($this->ravi->id);

        Event::fake([MessageSent::class]);
        MessageSent::announce($this->message($group, $this->asha));
        Event::assertDispatched(MessageSent::class, fn ($e) => $this->channels($e) === ["chat.{$group->id}.1", "user.{$this->me->id}"]);

        $this->open($this->me, $group)->assertSeeHtml('data-channel="chat.' . $group->id . '.1"');
    }

    public function test_someone_added_again_sees_what_they_missed(): void
    {
        $group = $this->group();
        $this->message($group, $this->asha, 'first days');
        Livewire::actingAs($this->ravi)->test(Chat::class)->call('deleteConversation', $group->id);
        $page  = $this->open($this->me, $group)->call('removeGroupMember', $this->ravi->id);
        $this->message($group, $this->asha, 'while ravi was out');
        $page->set('groupPeople', [$this->ravi->id])->call('addGroupPeople')->assertHasNoErrors();

        $this->open($this->ravi, $group)->assertSee('Me added Ravi')
            ->assertSee('while ravi was out')->assertSee('first days');
    }

    /* ── Admins ──────────────────────────────────────────────────────── */

    public function test_admins_can_be_made_and_unmade(): void
    {
        $group = $this->group();
        $page  = $this->open($this->me, $group)->call('setGroupAdmin', $this->asha->id, true);
        $this->assertSame('admin', $this->roles($group)['Asha']);

        $page->call('setGroupAdmin', $this->asha->id, false)
            ->call('setGroupAdmin', $this->me->id, false);   // not yourself
        $this->assertSame(['Me' => 'admin', 'Asha' => 'member', 'Ravi' => 'member'], $this->roles($group));
        $this->assertSame(['Me made Asha an admin', 'Me removed Asha as an admin'], $this->lines($group));
    }

    /* ── Leaving ─────────────────────────────────────────────────────── */

    public function test_when_the_only_admin_leaves_someone_else_becomes_admin(): void
    {
        $group = $this->group();
        $this->open($this->me, $group)->call('leaveGroup')
            ->assertDispatched('group-left')->assertSet('selectedConversationId', null)->assertDontSee('Office Group');

        $this->assertSame(['Asha' => 'admin', 'Ravi' => 'member'], $this->roles($group));
        $this->assertSame(['Me left', 'Asha is now an admin'], $this->lines($group));
    }

    public function test_leaving_keeps_the_admins_there_are(): void
    {
        $group = $this->group();
        $this->open($this->ravi, $group)->call('leaveGroup');

        $this->assertSame(['Me' => 'admin', 'Asha' => 'member'], $this->roles($group));
        $this->assertSame(['Ravi left'], $this->lines($group));
    }

    public function test_the_last_person_can_leave(): void
    {
        $group = $this->group();
        $group->members()->detach([$this->asha->id, $this->ravi->id]);
        $this->open($this->me, $group)->call('leaveGroup')->assertHasNoErrors();
        $this->assertSame([], $this->roles($group));
    }

    public function test_deleting_the_only_admins_account_hands_the_group_over(): void
    {
        $group = $this->group();
        $group->update(['created_by' => $this->asha->id]);
        $this->me->delete();
        $this->assertSame(['Asha' => 'admin', 'Ravi' => 'member'], $this->roles($group));
    }

    /* ── Name, photo, description ────────────────────────────────────── */

    public function test_changing_name_description_and_photo(): void
    {
        $group = $this->group();
        $page  = $this->open($this->me, $group)->call('openGroupPanel', 'edit')
            ->assertSet('groupName', 'Office Group')
            ->set('groupName', '  New   Name ')->set('groupDescription', " About\nus ")
            ->set('groupPhoto', $this->png())->call('saveGroupInfo')
            ->assertHasNoErrors()->assertSet('groupPanel', 'view')->assertSee('New Name');

        $first = $group->fresh();
        $this->assertSame(['New Name', "About\nus"], [$first->name, $first->description]);
        Storage::disk('public')->assertExists($first->photo);

        $page->call('openGroupPanel', 'edit')->set('groupPhoto', $this->png())->call('saveGroupInfo');
        Storage::disk('public')->assertMissing($first->photo);
        $second = $group->fresh()->photo;
        Storage::disk('public')->assertExists($second);

        $page->call('openGroupPanel', 'edit')->call('removeGroupPhoto')->set('groupDescription', '')->call('saveGroupInfo');
        Storage::disk('public')->assertMissing($second);
        $this->assertNull($group->fresh()->photo);
        $this->assertNull($group->fresh()->description);

        $page->call('openGroupPanel', 'edit')->call('saveGroupInfo');   // nothing changed: no line
        $this->assertSame([
            'Me changed the group name from “Office Group” to “New Name”', 'Me changed the group description', 'Me changed the group photo',
            'Me changed the group photo', 'Me removed the group description', 'Me removed the group photo',
        ], $this->lines($group));
    }

    public function test_the_name_is_required_and_the_description_is_limited(): void
    {
        $group = $this->group();
        $this->open($this->me, $group)->call('openGroupPanel', 'edit')
            ->set('groupName', '  ')->set('groupDescription', str_repeat('a', 501))->call('saveGroupInfo')
            ->assertHasErrors(['groupName', 'groupDescription']);
        $this->assertSame('Office Group', $group->fresh()->name);
    }

    /* ── System lines are not messages ───────────────────────────────── */

    public function test_system_lines_are_never_unread_and_cannot_be_acted_on(): void
    {
        $group = $this->group();
        $group->addSystemLine('Me added Ravi', $this->me->id);
        $line = $group->messages()->sole();

        $page = $this->open($this->me, $group);
        $this->assertSame(0, Livewire::actingAs($this->asha)->test(Chat::class, ['side' => 'groups'])->get('unreadCounts')[$group->id]);

        $this->actingAs($this->me);
        $page->call('setReply', $line->id)->assertSet('replyingToMessageId', null)
            ->call('pinMessage', $line->id)->call('toggleStar', $line->id)
            ->call('openForwardModal', $line->id)->assertSet('showForwardModal', false)
            ->call('startEdit', $line->id)->assertSet('editingMessageId', null);
        $this->assertNull($line->fresh()->pinned_at);
        $this->assertSame(0, DB::table('starred_messages')->count());

        $page->call('toggleReaction', $line->id, '👍')->assertStatus(403);
    }

    public function test_a_system_line_shows_without_a_sender_in_the_sidebar_and_export(): void
    {
        $group = $this->group();
        $group->addSystemLine('Asha added Ravi', $this->asha->id);

        $html = strip_tags(Livewire::actingAs($this->me)->test(Chat::class, ['side' => 'groups'])->html());
        $this->assertStringContainsString('Asha added Ravi', $html);
        $this->assertDoesNotMatchRegularExpression('/Asha:\s+Asha added/', $html);

        $text = $this->actingAs($this->me)->get(route('chat.export', $group->id))->streamedContent();
        $this->assertStringContainsString('] Asha added Ravi', $text);
    }
}
