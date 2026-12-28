<?php

namespace Tests\Feature;

use App\Events\ConversationUpdated;
use App\Events\MessageSent;
use App\Events\PollUpdated;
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

/** Polls, "only admins can send", and invite links. */
class GroupPollsAndSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;
    private User $ravi;
    private User $stranger;
    private Conversation $group;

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

        // I am the admin; Asha and Ravi are members
        $this->group = Conversation::create([
            'is_group' => true, 'name' => 'Office Group', 'created_by' => $this->me->id,
            'status' => 'accepted', 'last_message_at' => now(),
        ])->fresh();
        $this->group->members()->attach([
            $this->me->id => ['role' => 'admin'], $this->asha->id => ['role' => 'member'], $this->ravi->id => ['role' => 'member'],
        ]);
        $this->group->forceFill(['join_approval' => false])->save();   // asking first: GroupJoinRequestTest
    }

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function page(User $user)
    {
        return Livewire::actingAs($user)->test(Chat::class);
    }

    private function open(User $user)
    {
        return $this->page($user)->call('selectConversation', $this->group->id);
    }

    private function poll(bool $multiple = false, array $answers = ['Pizza', 'Dosa', 'Momos']): Message
    {
        $this->open($this->me)->call('openPollModal')
            ->set('pollQuestion', 'Lunch?')->set('pollOptions', $answers)->set('pollMultiple', $multiple)
            ->call('createPoll')->assertHasNoErrors()->assertSet('showPollModal', false);

        return $this->group->messages()->where('type', 'poll')->latest('id')->first();
    }

    /** Answer text => number of votes. */
    private function votes(Message $poll): array
    {
        return DB::table('poll_options')->leftJoin('poll_votes', 'option_id', '=', 'poll_options.id')
            ->where('message_id', $poll->id)->groupBy('poll_options.id', 'text')->orderBy('poll_options.id')
            ->selectRaw('text, count(user_id) as votes')->pluck('votes', 'text')->map(fn ($n) => (int) $n)->all();
    }

    private function option(Message $poll, string $text): int
    {
        return DB::table('poll_options')->where('message_id', $poll->id)->where('text', $text)->value('id');
    }

    /* ── Polls ───────────────────────────────────────────────────────── */

    public function test_anyone_in_the_group_can_send_a_poll(): void
    {
        Event::fake([MessageSent::class]);
        $this->open($this->asha)->call('openPollModal')->assertSee('New poll')
            ->set('pollQuestion', '  Lunch @Ravi? ')->set('pollOptions', ['Pizza', ' ', ' Dosa '])
            ->call('createPoll')
            ->assertSee('Choose one')->assertSee('Pizza')->assertSee('0 people voted')->assertSeeHtml('msg-mention');

        $poll = $this->group->messages()->sole();
        $this->assertSame(['poll', 'Lunch @Ravi?'], [$poll->type, $poll->body]);
        $this->assertSame(['Pizza' => 0, 'Dosa' => 0], $this->votes($poll));
        Event::assertDispatched(MessageSent::class, fn ($e) => $e->message['mentioned_ids'] === [$this->ravi->id]);
        Livewire::actingAs($this->ravi)->test(Chat::class, ['side' => 'groups'])->assertSee('📊 Lunch @Ravi?')->assertSet('unreadCounts.' . $this->group->id, 1);
    }

    public function test_a_poll_needs_a_question_and_two_different_answers(): void
    {
        $page = $this->open($this->me)->call('openPollModal')
            ->call('createPoll')->assertHasErrors(['pollQuestion', 'pollOptions'])
            ->set('pollQuestion', 'Lunch?')->set('pollOptions', ['Pizza', 'pizza'])
            ->call('createPoll')->assertHasErrors('pollOptions')->assertSee('Two answers are the same')
            ->set('pollOptions', array_map(fn ($i) => "Answer $i", range(1, 11)))
            ->call('createPoll')->assertHasErrors('pollOptions')
            ->set('pollOptions', ['Pizza', str_repeat('x', 101)])
            ->call('createPoll')->assertHasErrors('pollOptions');

        $page->set('pollOptions', ['a', 'b'])->call('removePollOption', 0)->assertCount('pollOptions', 2)
            ->call('addPollOption')->assertCount('pollOptions', 3)
            ->call('removePollOption', 0)->assertSet('pollOptions', ['b', '']);
        $this->assertSame(0, $this->group->messages()->count());
    }

    public function test_one_answer_polls_move_the_vote(): void
    {
        $poll = $this->poll();
        Event::fake([PollUpdated::class]);
        $page = $this->open($this->asha)->call('votePoll', $poll->id, $this->option($poll, 'Pizza'));
        $this->assertSame(['Pizza' => 1, 'Dosa' => 0, 'Momos' => 0], $this->votes($poll));

        $page->call('votePoll', $poll->id, $this->option($poll, 'Dosa'))->assertSee('1 person voted');
        $this->assertSame(['Pizza' => 0, 'Dosa' => 1, 'Momos' => 0], $this->votes($poll));

        $page->call('votePoll', $poll->id, $this->option($poll, 'Dosa'))->assertSee('0 people voted');
        $this->assertSame(['Pizza' => 0, 'Dosa' => 0, 'Momos' => 0], $this->votes($poll));

        Event::assertDispatchedTimes(PollUpdated::class, 3);
        Event::assertDispatched(PollUpdated::class, fn ($e) => $e->broadcastOn()[0]->name === 'private-chat.' . $this->group->id);
    }

    public function test_several_answers_and_who_voted(): void
    {
        $poll = $this->poll(multiple: true);
        $this->open($this->asha)->assertSee('Choose one or more')
            ->call('votePoll', $poll->id, $this->option($poll, 'Pizza'))
            ->call('votePoll', $poll->id, $this->option($poll, 'Momos'));
        $page = $this->open($this->me)->call('votePoll', $poll->id, $this->option($poll, 'Pizza'));

        $result = $page->instance()->polls[$poll->id];
        $this->assertSame(2, $result['voters']);
        $this->assertSame([100, 0, 50], array_column($result['options'], 'percent'));
        $page->call('showPollVotes', $poll->id)->assertSeeInOrder(['Votes', 'Pizza', 'Asha', 'You', 'Dosa', 'No votes', 'Momos', 'Asha']);

        // A new vote shows up when the page is told
        $this->open($this->ravi)->call('votePoll', $poll->id, $this->option($poll, 'Dosa'));
        $this->actingAs($this->me);
        $page->call('refreshPolls')->assertSee('3 people voted');
    }

    public function test_votes_are_only_for_polls_in_the_open_group(): void
    {
        $poll   = $this->poll();
        $pizza  = $this->option($poll, 'Pizza');
        $second = $this->poll();

        $this->page($this->stranger)->call('votePoll', $poll->id, $pizza);
        $this->open($this->asha)->call('votePoll', $second->id, $pizza);   // an answer of the other poll
        $this->assertSame(0, DB::table('poll_votes')->count());

        $poll->delete();
        $this->open($this->asha)->call('votePoll', $poll->id, $pizza);
        $this->assertSame(0, DB::table('poll_votes')->count());
    }

    public function test_polls_are_not_forwarded_or_made_outside_groups(): void
    {
        $poll = $this->poll();
        $chat = Conversation::create([
            'user_one_id' => $this->me->id, 'user_two_id' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);

        $this->page($this->me)
            ->call('openForwardModal', $poll->id)->assertSet('showForwardModal', false)
            ->call('forwardMessageDirect', $poll->id, $chat->id)
            ->call('selectConversation', $chat->id)
            ->call('openPollModal')->assertSet('showPollModal', false)
            ->set('pollQuestion', 'x')->set('pollOptions', ['a', 'b'])->call('createPoll');
        $this->assertSame(0, $chat->messages()->count());
    }

    public function test_a_poll_in_replies_pins_stars_info_and_export(): void
    {
        $poll = $this->poll();
        $this->open($this->asha)->call('votePoll', $poll->id, $this->option($poll, 'Dosa'));

        $this->open($this->me)
            ->call('setReply', $poll->id)->assertSet('replyingToPreview.body', '📊 Lunch?')
            ->call('pinMessage', $poll->id)->assertSee('📊 Lunch?')
            ->call('showMessageInfo', $poll->id)->assertSet('messageInfo.preview', '📊 Lunch?')
            ->call('toggleStar', $poll->id)->call('openStarred')->assertSee('📊 Lunch?');

        $text = $this->actingAs($this->me)->get(route('chat.export', $this->group->id))->streamedContent();
        $this->assertStringContainsString('📊 Poll: Lunch? (Pizza: 0, Dosa: 1, Momos: 0)', $text);
    }

    /* ── Only admins can send ────────────────────────────────────────── */

    public function test_only_admins_can_turn_it_on_and_the_group_sees_who_did(): void
    {
        $this->open($this->asha)->call('setAdminsOnly', true)->assertDispatched('drop-send-error');
        $this->assertFalse($this->group->fresh()->admins_only);

        Event::fake([ConversationUpdated::class]);
        $page = $this->open($this->me)->call('setAdminsOnly', true)->assertSee('Me allowed only admins to send messages');
        $this->assertTrue($this->group->fresh()->admins_only);
        Event::assertDispatched(ConversationUpdated::class, fn ($e) => $e->userId === $this->asha->id);

        $page->call('setAdminsOnly', true)->call('setAdminsOnly', false)->assertSee('Me allowed everyone to send messages');
        $this->assertSame(2, $this->group->messages()->where('type', 'system')->count());
    }

    public function test_members_cannot_send_in_any_way(): void
    {
        $old  = Message::create(['conversation_id' => $this->group->id, 'sender_id' => $this->asha->id, 'body' => 'old', 'type' => 'text']);
        $chat = Conversation::create([
            'user_one_id' => $this->asha->id, 'user_two_id' => $this->me->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);
        $other = Message::create(['conversation_id' => $chat->id, 'sender_id' => $this->asha->id, 'body' => 'x', 'type' => 'text']);
        $this->group->forceFill(['admins_only' => true])->save();
        Event::fake([UserTyping::class]);

        $this->open($this->asha)
            ->assertSee('Only admins can send messages in this group.')->assertDontSeeHtml('id="messageInput"')
            ->set('body', 'hello')->call('sendMessage')->assertDispatched('drop-send-error')
            ->set('voiceNote', UploadedFile::fake()->create('v.webm', 5, 'audio/webm'))->call('sendVoiceNote', 3)
            ->set('dropAttachment', UploadedFile::fake()->create('a.pdf', 5, 'application/pdf'))->call('sendDroppedFile', $this->group->id)
            ->call('openPollModal')->assertSet('showPollModal', false)
            ->set('pollQuestion', 'x')->set('pollOptions', ['a', 'b'])->call('createPoll')
            ->call('forwardMessageDirect', $other->id, $this->group->id)
            ->call('openForwardModal', $other->id)->set('forwardSearch', 'Office')->assertSet('forwardTargets', [])
            ->call('forwardTo', $this->group->id)
            ->call('startEdit', $old->id)->set('editBody', 'changed')->call('updateMessage')
            ->call('broadcastTyping', true);

        $this->assertSame(['old'], $this->group->messages()->pluck('body')->all());
        Event::assertNotDispatched(UserTyping::class);
    }

    public function test_admins_still_send_and_members_still_vote_and_react(): void
    {
        $this->group->forceFill(['admins_only' => true])->save();
        $poll = $this->poll();
        $this->open($this->me)->assertSeeHtml('id="messageInput"')->set('body', 'notice')->call('sendMessage')->assertHasNoErrors();
        $this->assertSame(2, $this->group->messages()->count());

        $this->open($this->asha)->call('votePoll', $poll->id, $this->option($poll, 'Dosa'))->call('toggleReaction', $poll->id, '👍');
        $this->assertSame(1, $this->votes($poll)['Dosa']);
        $this->assertSame(1, $poll->reactions()->count());
    }

    /* ── Invite link ─────────────────────────────────────────────────── */

    private function link(): string
    {
        $this->open($this->me)->call('newInviteLink');
        return $this->group->fresh()->invite_code;
    }

    private function openLink(User $user, string $code)
    {
        session(['join' => $code]);
        return $this->page($user);
    }

    public function test_someone_joins_with_the_link_after_saying_yes(): void
    {
        Message::create(['conversation_id' => $this->group->id, 'sender_id' => $this->asha->id, 'body' => 'before', 'type' => 'text']);
        $code = $this->link();

        $this->get('/join/' . $code)->assertRedirect(route('chat.index'))->assertSessionHas('join', $code);
        $page = $this->openLink($this->stranger, $code)->assertSee('Office Group')->assertSee('3 members')->assertDontSee('before');
        $this->assertSame(3, $this->group->members()->count());   // opening it changes nothing

        Event::fake([ConversationUpdated::class]);
        $page->call('joinGroup')->assertSet('selectedConversationId', $this->group->id)
            ->assertSee('Stranger joined with the invite link')->assertSee('before');
        $this->assertFalse($this->group->isAdmin($this->stranger->id));
        Event::assertDispatched(ConversationUpdated::class, fn ($e) => $e->userId === $this->asha->id);

        $this->assertNull(session('join'));   // asked only once

        // Already in it: goes straight to the group
        $this->openLink($this->asha, $code)->assertSet('inviteCode', '')->assertSet('selectedConversationId', $this->group->id);
    }

    public function test_signing_in_first_keeps_the_link(): void
    {
        $code = $this->link();
        auth()->logout();
        $this->get('/join/' . $code)->assertRedirect(route('login'));
        $this->assertSame(url('/join/' . $code), session('url.intended'));
    }

    public function test_old_and_turned_off_links_do_not_work(): void
    {
        $first = $this->link();
        $page  = $this->openLink($this->stranger, $first)->assertSee('Join group');
        $code  = $this->link();
        $this->assertNotSame($first, $code);

        $this->actingAs($this->stranger);
        $page->call('joinGroup')->assertSee("doesn't work any more", false);

        $this->open($this->me)->call('turnOffInviteLink')->assertSee('Me turned off the invite link');
        $this->openLink($this->stranger, $code)->assertSee("doesn't work any more", false)->call('joinGroup');
        $this->assertSame(3, $this->group->members()->count());
    }

    public function test_the_link_is_for_admins_and_changes_when_someone_is_removed(): void
    {
        $code = $this->link();
        $this->open($this->me)->call('openGroupPanel')->assertSee($code);
        $this->open($this->asha)->call('openGroupPanel')->assertDontSee($code)
            ->call('newInviteLink')->call('turnOffInviteLink');
        $this->assertSame($code, $this->group->fresh()->invite_code);
        $this->assertArrayNotHasKey('invite_code', $this->group->fresh()->toArray());

        $this->open($this->me)->call('removeGroupMember', $this->ravi->id);
        $this->assertNotSame($code, $this->group->fresh()->invite_code);
        $this->openLink($this->ravi, $code)->call('joinGroup');
        $this->assertFalse($this->group->members()->whereKey($this->ravi->id)->exists());
    }

    public function test_a_full_group_takes_nobody_else(): void
    {
        $code = $this->link();
        $now  = now();
        for ($i = $this->group->members()->count(); $i < Conversation::GROUP_MAX_MEMBERS; $i++) {
            $id = DB::table('users')->insertGetId(['name' => "U$i", 'email' => "u$i@example.com", 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
            $this->group->members()->attach($id, ['role' => 'member']);
        }
        $this->openLink($this->stranger, $code)->call('joinGroup')->assertDispatched('drop-send-error');
        $this->assertSame(Conversation::GROUP_MAX_MEMBERS, $this->group->members()->count());
    }
}
