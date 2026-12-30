<?php

namespace Tests\Feature;

use App\Livewire\Admin\Activity;
use App\Livewire\Admin\Teams as ManageTeams;
use App\Livewire\Admin\Users\Create;
use App\Livewire\Admin\Users\Edit;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Teams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TeamTest extends TestCase
{
    use RefreshDatabase;

    private User $boss;
    private User $ravi;
    private User $meena;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->boss = User::factory()->create(['name' => 'Boss', 'is_admin' => true, 'account_status' => 'active']);
        [$this->ravi, $this->meena] = array_map(
            fn ($name) => User::factory()->create(['name' => $name, 'is_admin' => false, 'account_status' => 'active']), ['Ravi', 'Meena']);
    }

    private function team(string $name = 'Avengers', User ...$people): Conversation
    {
        $this->actingAs($this->boss);

        return Teams::create($name, null, array_map(fn ($u) => $u->id, $people));
    }

    private function lines(Conversation $team): array
    {
        return Message::where('conversation_id', $team->id)->where('type', 'system')->orderBy('id')->pluck('body')->all();
    }

    public function test_an_admin_chooses_the_team_lead_and_who_works_under_them(): void
    {
        $lead = fn (Conversation $team, User $user) => $team->members()->find($user->id)->pivot->tl_id;
        $sana = User::factory()->create(['name' => 'Sana', 'account_status' => 'active']);

        // In a new team everyone is under the TL, except the admin
        $page = Livewire::actingAs($this->boss)->test(ManageTeams::class)->call('openForm')->set('name', 'Avengers')
            ->set('people', [(string) $this->boss->id, (string) $this->ravi->id, (string) $this->meena->id])->set('tl', (string) $this->ravi->id)->call('save')->assertHasNoErrors()->assertSee('TL: Ravi (TL-1)');
        $team = Conversation::teams()->sole();
        $this->assertTrue($this->ravi->fresh()->is_tl);
        $this->assertSame([null, null, $this->ravi->id], [$lead($team, $this->boss), $lead($team, $this->ravi), $lead($team, $this->meena)]);

        // More people: under the only TL, unless another choice is made
        $page->call('openPeople', $team->id)->assertSee('Under Ravi')->assertSet('tl', (string) $this->ravi->id)->set('people', [(string) $sana->id])->call('addPeople');
        $this->assertSame($this->ravi->id, $lead($team, $sana));
        $page->call('setUnder', $sana->id, '');
        $this->assertNull($lead($team, $sana));

        // A second TL takes Meena over; someone who is no TL or not in the team can not
        $page->call('setUnder', $this->meena->id, (string) $this->boss->id)->call('setUnder', $this->meena->id, '9999');
        $this->assertSame($this->ravi->id, $lead($team, $this->meena));
        $page->call('setLead', $sana->id, true)->assertSee('Under Sana')->assertSet('tl', '')->call('setUnder', $this->meena->id, (string) $sana->id);
        $this->assertSame([$this->meena->id => [$sana->id => 'Sana']], \App\Services\TodLeads::of([$this->boss->id, $this->ravi->id, $this->meena->id]));
        $this->assertSame([$this->meena->id], \App\Services\TodLeads::people($team->id, $sana->id));

        // A TL can be under another TL and stays a TL, but never under someone who is under them
        $page->call('setUnder', $sana->id, (string) $this->ravi->id)->call('setUnder', $this->ravi->id, (string) $sana->id)->call('setUnder', $this->ravi->id, (string) $this->ravi->id);
        $this->assertSame([$this->ravi->id, null, true], [$lead($team, $sana), $lead($team, $this->ravi), $sana->fresh()->is_tl]);
        $this->assertSame([$sana->id], \App\Services\TodLeads::people($team->id, $this->ravi->id));
        $page->call('setUnder', $sana->id, '');

        // No TL anymore, or gone from the team: nobody is under them
        $page->call('setLead', $sana->id, false);
        $this->assertSame([], \App\Services\TodLeads::of([$this->meena->id]));
        $page->call('setLead', $sana->id, true);
        $this->assertCount(1, \App\Services\TodLeads::of([$this->meena->id]));
        $page->call('removePerson', $sana->id);
        $this->assertSame([], \App\Services\TodLeads::of([$this->meena->id]));

        Livewire::test(Activity::class)->assertSee('Put Meena under the TL Sana in the team Avengers')->assertSee('Made Ravi a TL')->assertSee('Took Sana away from their TL in the team Avengers');
        Livewire::actingAs($this->ravi)->test(ManageTeams::class)->call('openPeople', $team->id)->assertForbidden();
    }

    public function test_an_admin_makes_a_team_and_chooses_its_people(): void
    {
        $page = Livewire::actingAs($this->boss)->test(ManageTeams::class)->assertSee('No teams yet')
            ->call('openForm')->call('save')->assertHasErrors('name')
            ->set('name', '  Avengers ')->set('people', [(string) $this->boss->id, (string) $this->ravi->id])->call('save')->assertHasNoErrors()->assertSet('box', '');
        $team = Conversation::teams()->sole();
        $this->assertSame('Avengers', $team->name);
        $this->assertSame(['admin', 'member'], [$team->roleOf($this->boss->id), $team->roleOf($this->ravi->id)]);

        $page->call('openForm')->set('name', 'avengers')->call('save')->assertHasErrors('name')->call('close')
            ->call('openPeople', $team->id)->call('addPeople')->assertHasErrors('people')
            ->set('people', [(string) $this->meena->id])->call('addPeople')->assertHasNoErrors()
            ->call('setAdmin', $this->meena->id, true)
            ->call('removePerson', $this->ravi->id)
            ->call('openForm', $team->id)->set('name', 'Avengers HQ')->call('save')->assertHasNoErrors();

        $this->assertSame([
            'Boss created the team', 'Boss added themselves and Ravi', 'Boss added Meena', 'Boss made Meena a team admin',
            'Boss removed Ravi from the team', 'Boss changed the team name from “Avengers” to “Avengers HQ”',
        ], $this->lines($team));
        Livewire::actingAs($this->boss)->test(Activity::class)->set('type', 'teams')
            ->assertSee('Created the team Avengers')->assertSee('Added Meena to the team Avengers')
            ->assertSee('Removed Ravi from the team Avengers')->assertSee('Name: Avengers → Avengers HQ');
    }

    public function test_only_admins_can_manage_teams(): void
    {
        $team = $this->team('Avengers', $this->ravi);

        $this->actingAs($this->ravi)->get('/teams/manage')->assertRedirect();
        $this->actingAs($this->boss)->get('/teams/manage')->assertOk()->assertSee('Avengers');

        // A page left open after the admin role was taken away
        $page = Livewire::actingAs($this->boss)->test(ManageTeams::class);
        $this->boss->update(['is_admin' => false]);
        $page->call('delete', $team->id)->assertForbidden();
        Livewire::actingAs($this->ravi)->test(Chat::class)->call('joinTeam', $team->id)->assertForbidden();
        $this->assertNotNull($team->fresh());
    }

    public function test_teams_have_their_own_list_and_people_see_only_theirs(): void
    {
        $team  = $this->team('Avengers', $this->ravi);
        $other = $this->team('Justice League', $this->meena);

        $this->actingAs($this->ravi)->get('/teams')->assertOk()->assertSee('Avengers')->assertDontSee('Justice League')->assertDontSee('New group');
        $this->actingAs($this->ravi)->get('/chat')->assertOk()->assertDontSee('Avengers');
        $this->actingAs($this->boss)->get('/teams')->assertOk()->assertSee('Other teams')->assertSee('Avengers')->assertSee('Justice League');
        Livewire::actingAs($this->ravi)->test(Chat::class)->call('selectConversation', $other->id)->assertForbidden();

        // Opened from the chats, the list changes to the teams, and back
        $own = Conversation::selfChatOf($this->ravi->id);
        Livewire::actingAs($this->ravi)->test(Chat::class)->assertSet('side', 'chats')
            ->call('selectConversation', $team->id)->assertSet('side', 'teams')->assertSee('Avengers')
            ->call('selectConversation', $own->id)->assertSet('side', 'chats');
        $this->actingAs($this->ravi)->get('/chat?conversation=' . $team->id)->assertOk()->assertSee('data-side="teams"', false);
    }

    public function test_an_admin_joins_a_team_in_the_open(): void
    {
        $team = $this->team('Avengers', $this->ravi);
        Message::create(['conversation_id' => $team->id, 'sender_id' => $this->ravi->id, 'body' => 'Secret plan']);

        Livewire::actingAs($this->boss)->test(Chat::class)->call('selectConversation', $team->id)->assertForbidden();
        Livewire::actingAs($this->boss)->test(Chat::class)->call('joinTeam', $team->id)
            ->assertSet('selectedConversationId', $team->id)->assertSee('Secret plan');
        $this->assertContains('Boss joined the team', $this->lines($team));
    }

    public function test_members_chat_but_cannot_change_who_is_in_the_team(): void
    {
        $team = $this->team('Avengers', $this->ravi, $this->meena);
        $chat = Livewire::actingAs($this->ravi)->test(Chat::class)->call('selectConversation', $team->id)
            ->set('body', 'Hello team')->call('sendMessage')->assertSee('Hello team');

        $chat->call('openGroupPanel')->assertSee('Team info')->assertDontSee('Leave group')->assertDontSee('Add people')->assertDontSee('Edit team')
            ->call('leaveGroup')->call('newInviteLink')->call('removeGroupMember', $this->meena->id)
            ->call('setGroupAdmin', $this->meena->id, true)->set('groupPeople', [(string) $this->boss->id])->call('addGroupPeople')
            ->call('openGroupPanel', 'edit')->assertSet('groupPanel', 'view')
            ->set('groupName', 'Mine')->set('groupDescription', '')->call('saveGroupInfo');

        $team->refresh();
        $this->assertSame('Avengers', $team->name);
        $this->assertNull($team->invite_code);
        $this->assertEqualsCanonicalizing([$this->ravi->id, $this->meena->id], $team->recipientIds(0));
        $this->assertSame('member', $team->roleOf($this->meena->id));

        // A team admin may change the name and who can write, but still not the people
        $this->actingAs($this->boss);
        Teams::setAdmin($team, $this->ravi, true);
        $chat = Livewire::actingAs($this->ravi)->test(Chat::class)->call('selectConversation', $team->id)
            ->call('openGroupPanel')->assertSee('Edit team')->assertDontSee('Invite link')->call('setAdminsOnly', true)
            ->call('openGroupPanel', 'edit')->set('groupName', 'A-Team')->call('saveGroupInfo')->assertHasNoErrors()
            ->call('removeGroupMember', $this->meena->id);
        $this->assertSame(['A-Team', true, 2], [$team->fresh()->name, $team->fresh()->admins_only, count($team->recipientIds(0))]);

        // Without its last team admin, everyone can write again
        $this->actingAs($this->boss);
        Teams::remove($team, $this->ravi);
        $this->assertFalse($team->fresh()->admins_only);
        $this->assertSame('member', $team->fresh()->roleOf($this->meena->id));
    }

    public function test_the_user_forms_put_people_in_teams(): void
    {
        $a = $this->team('Avengers', $this->ravi);
        $b = $this->team('Backend');
        Message::create(['conversation_id' => $a->id, 'sender_id' => $this->ravi->id, 'body' => 'Old message']);
        $form = ['name' => 'Asha', 'email' => 'asha@example.test', 'password' => 'Str0ng!Passw0rd'];
        $chat = Conversation::selfChatOf($this->ravi->id);

        Livewire::actingAs($this->boss)->test(Create::class)->assertSee('Avengers')
            ->set($form)->set('teams', [(string) $chat->id])->call('save')->assertHasErrors('teams.0');
        Livewire::actingAs($this->boss)->test(Create::class)
            ->set($form)->set('teams', [(string) $a->id])->call('save')->assertHasNoErrors();
        $asha = User::where('email', 'asha@example.test')->sole();
        $this->assertSame('member', $a->fresh()->roleOf($asha->id));
        Livewire::actingAs($asha)->test(Chat::class)->call('selectConversation', $a->id)->assertSee('Old message');

        Livewire::actingAs($this->boss)->test(Edit::class, ['user' => $asha])->assertSet('teams', [(string) $a->id])
            ->set('teams', [(string) $b->id])->call('update')->assertHasNoErrors();
        $this->assertNull($a->fresh()->roleOf($asha->id));
        $this->assertSame('member', $b->fresh()->roleOf($asha->id));
    }

    public function test_when_a_team_is_full_the_new_user_is_not_made(): void
    {
        $team = $this->team('Avengers', ...User::factory()->count(Conversation::GROUP_MAX_MEMBERS)->create()->all());

        Livewire::actingAs($this->boss)->test(Create::class)
            ->set(['name' => 'Asha', 'email' => 'asha@example.test', 'password' => 'Str0ng!Passw0rd'])
            ->set('teams', [(string) $team->id])->call('save')->assertHasErrors('teams');
        $this->assertDatabaseMissing('users', ['email' => 'asha@example.test']);
    }

    public function test_a_deleted_team_is_gone_for_everyone(): void
    {
        $team = $this->team('Avengers', $this->ravi);
        $open = Livewire::actingAs($this->ravi)->test(Chat::class)->call('selectConversation', $team->id);

        Livewire::actingAs($this->boss)->test(ManageTeams::class)->call('delete', $team->id)->assertSee('No teams yet');

        $open->call('refreshConversationData')->assertDispatched('group-gone')->assertSet('selectedConversationId', null);
        $this->actingAs($this->ravi)->get('/teams')->assertOk()->assertDontSee('Avengers')->assertSee('You are not in a team yet');
        $this->assertSoftDeleted('conversations', ['id' => $team->id]);
        $this->team('Avengers', $this->ravi);   // the name is free again
    }

    public function test_the_menu_counts_new_messages_on_each_side(): void
    {
        $team = $this->team('Avengers', $this->ravi, $this->meena);
        Message::create(['conversation_id' => $team->id, 'sender_id' => $this->meena->id, 'body' => 'Hi']);

        $page = Livewire::actingAs($this->ravi)->test(Chat::class);
        $this->assertSame(['chats' => 0, 'groups' => 0, 'teams' => 1], $page->instance()->sideCounts());
        $page->call('selectConversation', $team->id);
        $this->assertSame(0, $page->instance()->sideCounts()['teams']);
    }
}
