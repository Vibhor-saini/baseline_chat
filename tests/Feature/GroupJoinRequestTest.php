<?php

namespace Tests\Feature;

use App\Events\ConversationUpdated;
use App\Events\JoinRequestChanged;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

/** People who open an invite link ask first; a group admin says yes or no. */
class GroupJoinRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;
    private User $stranger;
    private Conversation $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Event::fake([JoinRequestChanged::class, ConversationUpdated::class]);

        $this->me       = $this->user('Me');
        $this->asha     = $this->user('Asha');
        $this->stranger = $this->user('Stranger');

        $this->group = Conversation::create([
            'is_group' => true, 'name' => 'Office Group', 'created_by' => $this->me->id,
            'status' => 'accepted', 'last_message_at' => now(),
        ])->fresh();
        $this->group->members()->attach([$this->me->id => ['role' => 'admin'], $this->asha->id => ['role' => 'member']]);
        $this->group->newInviteCode();
        Message::create(['conversation_id' => $this->group->id, 'sender_id' => $this->asha->id, 'body' => 'secret plan', 'type' => 'text']);
    }

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => strtolower($name) . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function open(User $user)
    {
        return Livewire::actingAs($user)->test(Chat::class)->call('selectConversation', $this->group->id);
    }

    private function openLink(User $user)
    {
        session(['join' => $this->group->fresh()->invite_code]);
        return Livewire::actingAs($user)->test(Chat::class);
    }

    private function isMember(User $user): bool
    {
        return $this->group->members()->whereKey($user->id)->exists();
    }

    private function told(string $kind, User $user): void
    {
        Event::assertDispatched(JoinRequestChanged::class, fn ($e) => $e->kind === $kind && $e->userIds === [$user->id]);
    }

    public function test_the_link_only_sends_a_request(): void
    {
        $page = $this->openLink($this->stranger)->assertSee('Ask to join')->call('joinGroup')->assertSee('Request sent');
        $this->assertFalse($this->isMember($this->stranger));
        $page->call('selectConversation', $this->group->id)->assertDontSee('secret plan');
        $this->told('asked', $this->me);   // only the admin, not Asha

        // Opening it again shows the same, and asking twice changes nothing
        $this->openLink($this->stranger)->assertSee('Request sent')->call('joinGroup');
        $this->assertSame(1, DB::table('group_join_requests')->count());
        Event::assertDispatchedTimes(JoinRequestChanged::class, 1);
    }

    public function test_an_admin_approves(): void
    {
        $this->openLink($this->stranger)->call('joinGroup');

        $this->open($this->me)->assertSee('Stranger wants to join')->assertSee('waiting to join')
            ->call('openGroupPanel')->assertSee('Wants to join (1)')->assertDontSee('stranger@example.com')
            ->call('approveJoinRequest', $this->stranger->id)
            ->assertDontSee('Wants to join')->assertSee('Me approved Stranger’s request to join');

        $this->assertTrue($this->isMember($this->stranger));
        $this->assertFalse($this->group->isAdmin($this->stranger->id));
        $this->assertSame(0, DB::table('group_join_requests')->count());
        $this->told('approved', $this->stranger);
        Event::assertDispatched(ConversationUpdated::class, fn ($e) => $e->userId === $this->stranger->id);
        $this->open($this->stranger)->assertSee('secret plan');
    }

    public function test_an_admin_declines_and_they_can_ask_again(): void
    {
        $this->openLink($this->stranger)->call('joinGroup');
        $this->open($this->me)->call('declineJoinRequest', $this->stranger->id)->assertSee('Me declined Stranger’s request to join');

        $this->assertFalse($this->isMember($this->stranger));
        $this->told('declined', $this->stranger);
        $this->openLink($this->stranger)->assertSee('Ask to join')->call('joinGroup')->assertSee('Request sent');
    }

    public function test_the_request_can_be_taken_back(): void
    {
        $this->openLink($this->stranger)->call('joinGroup');
        $admin = $this->open($this->me);
        $this->openLink($this->stranger)->call('withdrawJoinRequest')->assertSet('inviteCode', '');
        $this->told('withdrawn', $this->me);

        $this->actingAs($this->me);
        $admin->call('approveJoinRequest', $this->stranger->id);   // clicked before their list was reloaded
        $this->assertFalse($this->isMember($this->stranger));
    }

    public function test_members_who_are_not_admins_cannot_see_or_answer(): void
    {
        $this->openLink($this->stranger)->call('joinGroup');
        $this->open($this->asha)->assertDontSee('wants to join')->assertDontSee('waiting to join')
            ->call('openGroupPanel')->assertDontSee('Wants to join')
            ->call('approveJoinRequest', $this->stranger->id)
            ->call('declineJoinRequest', $this->stranger->id)
            ->call('setJoinApproval', false);

        $this->assertFalse($this->isMember($this->stranger));
        $this->assertSame(1, DB::table('group_join_requests')->count());
        $this->assertTrue($this->group->fresh()->join_approval);

        $this->openLink($this->stranger)->call('approveJoinRequest', $this->stranger->id);
        $this->assertFalse($this->isMember($this->stranger));
    }

    public function test_nobody_is_let_in_without_asking(): void
    {
        $this->open($this->me)->call('approveJoinRequest', $this->stranger->id);
        $this->assertFalse($this->isMember($this->stranger));
    }

    public function test_approval_can_be_turned_off(): void
    {
        $this->openLink($this->stranger)->call('joinGroup');
        $this->open($this->me)->call('setJoinApproval', false)->assertSee('Me let people join with the invite link without approval');

        // Someone who was waiting can now join at once
        $this->openLink($this->stranger)->assertSee('Join group')->call('joinGroup')->assertSet('selectedConversationId', $this->group->id);
        $this->assertTrue($this->isMember($this->stranger));
        $this->assertSame(0, DB::table('group_join_requests')->count());
    }

    public function test_adding_someone_who_asked_ends_the_request(): void
    {
        $this->openLink($this->stranger)->call('joinGroup');
        $this->group->admit([$this->stranger->id]);
        $this->assertSame(0, DB::table('group_join_requests')->count());
    }

    public function test_a_full_group_cannot_take_a_waiting_person(): void
    {
        $this->openLink($this->stranger)->call('joinGroup');
        for ($i = 2; $i < Conversation::GROUP_MAX_MEMBERS; $i++) {
            $id = DB::table('users')->insertGetId(['name' => "U$i", 'email' => "u$i@example.com", 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
            $this->group->members()->attach($id, ['role' => 'member']);
        }
        $this->open($this->me)->call('openGroupPanel')->call('approveJoinRequest', $this->stranger->id)
            ->assertHasErrors('joinRequests')->assertSee('This group is full');
        $this->assertFalse($this->isMember($this->stranger));
        $this->assertSame(1, DB::table('group_join_requests')->count());
    }

    public function test_the_live_message_goes_only_to_the_people_named(): void
    {
        $event = new JoinRequestChanged('asked', $this->group, [$this->me->id], 'Stranger');
        $this->assertSame(['private-user.' . $this->me->id], array_map(fn ($c) => $c->name, $event->broadcastOn()));
        $this->assertSame(['kind', 'groupId', 'group', 'by', 'key'], array_keys($event->broadcastWith()));
    }
}
