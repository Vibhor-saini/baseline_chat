<?php

namespace Tests\Feature;

use App\Events\ConversationUpdated;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tod;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class TodTest extends TestCase
{
    use RefreshDatabase;

    private const ONLINE = ['client' => 'Meera', 'project' => 'Shop site', 'upwork' => 'Baseline Dev', 'online_task' => 'Fix the cart'];

    private User $boss;
    private User $asha;
    private User $ravi;
    private Conversation $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2027-01-08 19:05');
        Event::fake([ConversationUpdated::class]);

        [$this->boss, $this->asha, $this->ravi] = array_map(fn ($name) => User::factory()->create(
            ['name' => $name, 'is_admin' => $name === 'Boss', 'account_status' => 'active']), ['Boss', 'Asha', 'Ravi']);
        $this->team = $this->group('Avengers', true);
    }

    private function group(string $name, bool $team): Conversation
    {
        $group = Conversation::create(['is_group' => true, 'name' => $name, 'status' => 'accepted', 'last_message_at' => now()]);
        $group->forceFill(['is_team' => $team])->save();
        $group->members()->attach([$this->boss->id => ['role' => 'admin'], $this->asha->id => ['role' => 'member'], $this->ravi->id => ['role' => 'member']]);

        return $group;
    }

    private function tab(User $user, ?Conversation $in = null)
    {
        return Livewire::actingAs($user)->test(Chat::class)->call('selectConversation', ($in ?? $this->team)->id)->call('setActiveTab', 'tod');
    }

    private function fill($page, int $i, array $values)
    {
        foreach ($values as $field => $value) $page->set("todProjects.$i.$field", $value);

        return $page;
    }

    public function test_a_developer_adds_the_tod_and_the_whole_team_sees_it(): void
    {
        $page = $this->tab($this->ravi)->assertSee('No TOD yet')->assertSee('Not added yet: Asha, Ravi')->call('openTodForm');
        $this->fill($page, 0, self::ONLINE + ['online_hours' => '4,5'])->call('addTodProject')->call('setTodKind', 1, 'offline');
        $this->fill($page, 1, ['offline_project' => 'Office site', 'offline_task' => "Banner\nFooter", 'offline_hours' => '3.5', 'project' => 'left from before'])
            ->call('saveTod')->assertHasNoErrors()->assertSet('todTeamId', null)->assertSee('Change my TOD');

        $this->assertEquals([
            ['kind' => 'online'] + self::ONLINE + ['online_hours' => 4.5, 'offline_project' => null, 'offline_hours' => null, 'offline_task' => null, 'note' => null],
            ['kind' => 'offline', 'client' => null, 'upwork' => null, 'offline_project' => 'Office site', 'offline_task' => "Banner\nFooter", 'offline_hours' => 3.5, 'note' => null],
        ], Tod::sole()->projects);
        $this->assertSame(['Ravi added the TOD'], Message::where('type', 'system')->pluck('body')->all());
        Event::assertDispatched(ConversationUpdated::class, fn ($e) => $e->userId === $this->asha->id);

        foreach ([$this->asha, $this->boss] as $user) {
            $this->tab($user)->assertSee('Fix the cart')->assertSee('Office site')->assertSeeInOrder(['Status:', 'tod-kind--online', 'Client name:', 'Meera', 'Project name:', 'Upwork:', 'Task:', 'Online hours:', '4.5<', 'tod-kind--offline', 'Client name:', '-<', 'Office site', 'Offline hours:', '3.5<'], false)
                ->assertSee('Not added yet: Asha')->assertDontSee('Not added yet: Asha, Ravi')->assertDontSee('left from before');
        }
    }

    public function test_one_project_billed_both_ways_and_changed_later(): void
    {
        $page = $this->tab($this->ravi)->call('openTodForm')->call('setTodKind', 0, 'both');
        $this->fill($page, 0, self::ONLINE + ['offline_task' => 'Extra pages', 'offline_hours' => '8'])->call('saveTod')->assertHasNoErrors()->assertSeeInOrder(['tod-kind--online', 'tod-kind--offline'], false);
        $this->assertSame('Shop site', Tod::sole()->projects[0]['offline_project']);
        $this->assertNull(Tod::sole()->projects[0]['online_hours']);

        $page->call('openTodForm')->assertSet('todProjects.0.online_task', 'Fix the cart')
            ->set('todProjects.0.online_hours', '5')->set('todProjects.0.offline_hours', '3')->call('saveTod')->assertSee('<dt>Online hours:</dt><dd>5</dd>', false)->assertSee('<dt>Offline hours:</dt><dd>3</dd>', false);
        $this->assertSame(1, Tod::count());
        $this->assertSame(1, Message::where('type', 'system')->count());
    }

    public function test_an_online_project_can_have_offline_billing_too(): void
    {
        $page = $this->tab($this->ravi)->call('openTodForm')->assertSee('(if any)');
        $this->fill($page, 0, self::ONLINE + ['online_hours' => '6', 'offline_hours' => '2', 'offline_task' => 'Client call'])
            ->call('saveTod')->assertHasNoErrors()->assertSee('<dt>Online hours:</dt><dd>6</dd>', false)->assertSee('<dt>Offline hours:</dt><dd>2</dd>', false)->assertSee('Client call');

        $page->call('openTodForm')->set('todProjects.0.offline_hours', 'two')->call('saveTod')->assertHasErrors('todProjects.0.offline_hours')
            ->set('todProjects.0.online_hours', '8')->set('todProjects.0.offline_hours', '')->set('todProjects.0.offline_task', '')->call('saveTod')->assertHasNoErrors()
            ->assertDontSee('tod-kind--offline', false);
    }

    public function test_a_day_has_at_least_eight_hours(): void
    {
        $page = $this->tab($this->ravi)->call('openTodForm');
        $this->fill($page, 0, self::ONLINE + ['online_hours' => '5', 'offline_hours' => '1.5'])
            ->call('saveTod')->assertHasErrors('todProjects')->assertSee('Add 1.5 more, online or offline.');
        $page->call('addTodProject')->call('setTodKind', 1, 'offline');
        // What is left in a field that is not asked for does not count
        $this->fill($page, 1, ['offline_project' => 'Office site', 'offline_task' => 'Banner', 'offline_hours' => '1', 'online_hours' => '5'])
            ->call('saveTod')->assertSee('Add 0.5 more');
        $this->assertSame(0, Tod::count());

        $page->set('todProjects.1.offline_hours', '1.5')->call('saveTod')->assertHasNoErrors()
            ->assertSeeInOrder(['Shop site', 'Baseline Dev', 'Fix the cart', 'Offline hours:', 'Office site', 'Banner', 'Total online billing: <strong>5 hours'], false);
        $this->assertSame(1, Tod::count());
    }

    public function test_what_is_missing_or_wrong_is_said(): void
    {
        $page = $this->tab($this->ravi)->call('openTodForm')->set('todProjects.0.online_hours', '25')->call('saveTod')
            ->assertHasErrors(['todProjects.0.client', 'todProjects.0.project', 'todProjects.0.upwork', 'todProjects.0.online_task', 'todProjects.0.online_hours'])
            ->assertHasNoErrors('todProjects.0.offline_task')->assertSee('Write the Upwork ID name.')->assertSee('Write the client name.');
        $page->call('setTodKind', 0, 'offline')->call('saveTod')->assertHasErrors(['todProjects.0.offline_project', 'todProjects.0.offline_task']);
        $page->call('removeTodProject', 0)->assertCount('todProjects', 1);
        $page->set('todProjects', [])->call('saveTod')->assertHasErrors('todProjects');
        $this->assertSame(0, Tod::count());
    }

    public function test_the_next_day_starts_with_the_same_projects_and_old_days_stay(): void
    {
        $this->fill($this->tab($this->ravi)->call('openTodForm'), 0, self::ONLINE + ['online_hours' => '9'])->call('saveTod')->assertHasNoErrors();

        $this->travelTo('2027-01-09 02:00');   // the same shift, after midnight
        $this->tab($this->ravi)->assertSee('Today, Friday, 8 January')->assertSee('Change my TOD');

        $this->travelTo('2027-01-09 19:00');
        $page = $this->tab($this->ravi)->assertSee('Today, Saturday, 9 January')->assertSee('No TOD yet')->call('openTodForm')
            ->assertSet('todProjects.0.client', 'Meera')->assertSet('todProjects.0.online_task', '')->assertSet('todProjects.0.online_hours', '')->call('closeTodForm');
        $page->call('showTodDay', '2027-01-08')->assertSee('Fix the cart')->assertDontSee('Not added yet')->assertDontSee('Change my TOD')
            ->call('showTodDay', '2027-02-01')->assertSee('Today, Saturday, 9 January')->call('showTodDay', 'nonsense')->assertSee('Today, Saturday, 9 January');
    }

    public function test_a_day_is_chosen_in_the_date_box(): void
    {
        $today = Tod::today();
        $day   = Carbon::parse($today)->subDays(12)->format('Y-m-d');
        $old   = ['kind' => 'online', 'client' => 'Old client', 'project' => 'Site', 'upwork' => 'A', 'online_task' => 'Fix', 'online_hours' => 8];
        Tod::create(['conversation_id' => $this->team->id, 'user_id' => $this->ravi->id, 'day' => $day, 'projects' => [$old]]);

        $page = $this->tab($this->asha)->assertSet('todDate', $today)->assertDontSee('Old client')
            ->set('todDate', $day)->assertSee('Old client')->assertSet('todDay', $day)
            ->call('showTodDay', '')->assertSet('todDate', $today)->assertDontSee('Old client');

        // No date, no real date or one still to come: today
        foreach (['', 'x', '2026-02-31', Carbon::parse($today)->addDay()->format('Y-m-d')] as $wrong) {
            $page->set('todDate', $day)->set('todDate', $wrong)->assertSet('todDay', '')->assertSet('todDate', $today);
        }
    }

    public function test_it_is_the_first_tab_of_a_team(): void
    {
        $this->tab($this->ravi)->assertSeeInOrder(["setActiveTab('tod')", "setActiveTab('chat')"], false);
    }

    public function test_only_teams_have_it_and_only_for_their_people(): void
    {
        $group = $this->group('Friends', false);
        $this->tab($this->ravi, $group)->assertDontSee('Tasks of the day')->call('openTodForm')->assertSet('todTeamId', null);
        $this->tab($this->ravi)->call('selectConversation', $group->id)->assertSet('activeTab', 'chat');

        // The form belongs to the team it was opened in
        $page = $this->fill($this->tab($this->ravi)->call('openTodForm'), 0, self::ONLINE);
        $other = $this->group('Second', true);
        $page->call('selectConversation', $other->id)->assertDontSee('Your TOD')->call('saveTod');
        $this->assertSame(0, Tod::count());
        $page->call('selectConversation', $this->team->id)->assertSet('todProjects.0.client', 'Meera');

        $this->team->removeMember($this->ravi->id);
        $page->call('saveTod')->assertSet('selectedConversationId', null);
        $this->assertSame(0, Tod::count());
    }

    public function test_a_note_shows_only_when_it_is_written(): void
    {
        foreach (['online', 'offline', 'both'] as $i => $kind) {
            $this->travelTo('2027-01-' . (11 + $i) . ' 19:05');
            $page = $this->tab($this->ravi)->call('openTodForm')->assertSet('todProjects.0.note', '')->call('setTodKind', 0, $kind)->assertSee('Note');
            $this->fill($page, 0, self::ONLINE + ['online_hours' => '8', 'offline_project' => 'Office site', 'offline_task' => 'Banner', 'offline_hours' => '8'])
                ->call('saveTod')->assertHasNoErrors()->assertDontSee('<dt>Note:</dt>', false);

            $page->call('openTodForm')->set('todProjects.0.note', ' Client put it on hold ')->call('saveTod')->assertHasNoErrors()
                ->assertSee('<dt>Note:</dt>', false)->assertSee('Client put it on hold');
            $this->assertSame('Client put it on hold', Tod::latest('id')->first()->projects[0]['note']);
            $this->tab($this->asha)->assertSee('Client put it on hold');
        }
        $page->call('openTodForm')->set('todProjects.0.note', str_repeat('a', 1001))->call('saveTod')->assertHasErrors('todProjects.0.note');
    }

    /** Makes someone the TL of everyone else in the team but the admin. */
    private function lead(User $user): void
    {
        $user->forceFill(['is_tl' => true])->save();
        \DB::table('group_members')->where('conversation_id', $this->team->id)->whereNotIn('user_id', [$user->id, $this->boss->id])->update(['tl_id' => $user->id]);
    }

    public function test_a_team_lead_writes_the_tod_of_everyone_in_one_form(): void
    {
        $nina = User::factory()->create(['name' => 'Nina', 'account_status' => 'active']);
        $this->team->members()->attach($nina->id, ['role' => 'member']);
        $this->lead($this->ravi);
        Tod::create(['conversation_id' => $this->team->id, 'user_id' => $this->asha->id, 'day' => '2027-01-07', 'projects' => [['kind' => 'online'] + self::ONLINE + ['online_hours' => 8]]]);

        $page = $this->tab($this->ravi)->assertSee('Fill team TOD')->call('openTeamTodForm')->assertSee('Team TOD')->assertSee('Choose all who have none')
            ->assertSet('todProjects.0.for', $this->ravi->id)
            ->call('pickMissingTodPeople')->assertCount('todProjects', 3)->assertDontSee('Choose all who have none')
            ->assertSet('todProjects.1.client', 'Meera')->assertSet('todProjects.1.online_task', '')   // Asha's projects of yesterday
            ->call('toggleTodPerson', $nina->id);
        $this->fill($page, 0, self::ONLINE + ['online_hours' => '8']);
        $page->call('addTodProject', $this->asha->id)->call('setTodKind', 3, 'offline');
        $this->fill($page, 1, self::ONLINE + ['online_hours' => '5']);
        $this->fill($page, 3, ['offline_project' => 'Office site', 'offline_task' => 'Banner', 'offline_hours' => '2']);

        // One is not complete: nobody is saved, and it says who
        $page->call('saveTod')->assertHasErrors("todPerson.{$this->asha->id}")->assertHasNoErrors("todPerson.{$this->ravi->id}")
            ->assertSee('Add 1 more, online or offline.')->assertSee('Please check: Asha.');
        $this->assertSame(1, Tod::count());

        $page->set('todProjects.3.offline_hours', '3')->call('saveTod')->assertHasNoErrors()->assertSet('todTeamId', null)->assertSet('todPeople', [])->assertSee('Not added yet: Nina');
        $this->assertSame([8.0, 0.0], [($mine = Tod::where('user_id', $this->ravi->id)->sole())->hours('online'), $mine->hours('offline')]);
        $asha = Tod::where('user_id', $this->asha->id)->latest('day')->first();
        $this->assertSame([5.0, 3.0], [$asha->hours('online'), $asha->hours('offline')]);
        $this->assertArrayNotHasKey('for', $asha->projects[0]);
        $this->assertSame('Ravi added the TOD of Asha and themselves', Message::where('type', 'system')->sole()->body);

        // Changing the TOD of someone else is said too, saving without a change is not
        $page->assertSee('Change team TOD')->assertSee('Total online billing: <strong>13 hours', false)
            ->call('openTeamTodForm')->assertCount('todProjects', 3)->call('saveTod')->assertHasNoErrors();   // everyone who has one is in it
        $page->call('openTeamTodForm')->set('todProjects.1.note', 'Client on hold')->set('todTeamNote', 'We need 3 new projects')->call('saveTod')->assertHasNoErrors();
        $this->assertSame(['Ravi added the TOD of Asha and themselves', 'Ravi changed the TOD of Asha'], Message::where('type', 'system')->oldest('id')->pluck('body')->all());

        // The team sees it all, but only the TL changes it
        $this->tab($this->asha)->assertSee('Client on hold')->assertSee('We need 3 new projects')->assertSee('Ravi (TL) adds your TOD.')
            ->assertDontSee('Change my TOD')->assertDontSee('please remove yours')->call('removeTod', $this->asha->id);
        $this->assertNotNull($asha->fresh());

        // The note can be changed and taken away, and so can a TOD
        $this->actingAs($this->ravi);
        $page->call('openTeamTodForm')->assertSet('todTeamNote', 'We need 3 new projects')->set('todTeamNote', 'Only 2')->call('saveTod')->assertSee('Only 2');
        $page->call('openTeamTodForm')->set('todTeamNote', ' ')->call('saveTod')->assertDontSee('Please note');
        $page->call('removeTod', $this->asha->id)->assertSee('Not added yet: Asha, Nina')->assertSee('Total online billing: <strong>8 hours', false);
        $this->assertSame('Ravi removed the TOD of Asha', Message::where('type', 'system')->latest('id')->first()->body);
    }

    public function test_taking_someone_out_keeps_what_was_typed(): void
    {
        $this->lead($this->ravi);
        $page = $this->tab($this->ravi)->call('openTeamTodForm')->call('toggleTodPerson', $this->asha->id)->set('todProjects.1.client', 'Typed for Asha')
            ->call('toggleTodPerson', $this->asha->id)->assertSee('Choose all who have none');
        $this->fill($page, 0, self::ONLINE + ['online_hours' => '8'])->call('toggleTodPerson', $this->asha->id)->assertCount('todProjects', 2)->assertSet('todProjects.1.client', 'Typed for Asha')
            ->call('toggleTodPerson', $this->asha->id)->call('saveTod')->assertHasNoErrors();
        $this->assertSame([$this->ravi->id], Tod::pluck('user_id')->all());

        // Nobody chosen
        $page->call('openTeamTodForm')->call('toggleTodPerson', $this->ravi->id)->assertSee('Nobody is chosen yet.')->call('saveTod')->assertHasErrors('todProjects')->assertSee('Choose the people first.');
    }

    public function test_a_tod_that_was_added_meanwhile_is_not_replaced_unseen(): void
    {
        $this->lead($this->ravi);
        $page = $this->tab($this->ravi)->call('openTeamTodForm')->call('toggleTodPerson', $this->ravi->id)->call('toggleTodPerson', $this->asha->id);
        $this->fill($page, 1, self::ONLINE + ['online_hours' => '8']);
        Tod::create(['conversation_id' => $this->team->id, 'user_id' => $this->asha->id, 'day' => '2027-01-08', 'projects' => [['kind' => 'online', 'client' => 'Her own', 'online_hours' => 9] + self::ONLINE]]);

        $page->call('saveTod')->assertHasErrors("todPerson.{$this->asha->id}")->assertSee('Someone else just added or changed this TOD.');
        $this->assertSame('Her own', Tod::sole()->projects[0]['client']);
        $page->call('saveTod')->assertHasNoErrors();
        $this->assertSame('Meera', Tod::sole()->projects[0]['client']);
    }

    public function test_only_a_team_lead_writes_for_others(): void
    {
        // An admin is no team lead on their own
        $this->tab($this->boss)->assertDontSee('Fill team TOD')->call('openTeamTodForm')->assertSet('todTeamId', null);

        $page = $this->tab($this->ravi)->assertDontSee('Fill team TOD')->call('openTeamTodForm')->assertSet('todTeamId', null)
            ->call('openTodForm')->call('toggleTodPerson', $this->asha->id)->call('pickMissingTodPeople')->call('addTodProject', $this->asha->id)->assertCount('todProjects', 1);
        $this->fill($page, 0, self::ONLINE + ['online_hours' => '8', 'for' => $this->asha->id])->call('saveTod')->assertHasErrors('todProjects');
        $this->assertSame(0, Tod::count());

        // Someone from outside, and a team lead who is one no longer
        $this->lead($this->ravi);
        $other = User::factory()->create(['account_status' => 'active']);
        $page  = $this->tab($this->ravi)->call('openTeamTodForm')->call('toggleTodPerson', $other->id)->assertCount('todPeople', 1)->call('toggleTodPerson', $this->asha->id);
        foreach ([0, 1] as $i) $this->fill($page, $i, self::ONLINE + ['online_hours' => '8']);
        $this->ravi->forceFill(['is_tl' => false])->save();
        $page->call('saveTod')->assertHasErrors('todProjects');
        $this->lead($this->ravi);
        $this->team->removeMember($this->asha->id);
        $page->call('saveTod')->assertHasErrors("todPerson.{$this->asha->id}")->assertSee('does not work under you in this team anymore');
        $this->assertSame(0, Tod::count());
        $page->call('toggleTodPerson', $this->asha->id)->call('saveTod')->assertHasNoErrors();
        $this->assertSame([$this->ravi->id], Tod::pluck('user_id')->all());
    }

    public function test_people_of_a_team_lead_do_not_add_their_own(): void
    {
        // Added before Ravi became the TL, with the form open for another go
        $page = $this->fill($this->tab($this->asha)->call('openTodForm'), 0, self::ONLINE + ['online_hours' => '8'])->call('saveTod')->assertHasNoErrors()->call('openTodForm');
        $this->lead($this->ravi);
        $page->set('todProjects.0.client', 'Changed')->call('saveTod')->assertDispatched('drop-send-error', fn ($e, $p) => str_contains($p['message'], 'Your TL, Ravi, adds your TOD'));
        $this->assertSame('Meera', Tod::sole()->projects[0]['client']);

        // Reminded to remove it, nobody else's can be removed
        $this->tab($this->asha)->assertSee('please remove yours')->assertDontSee('Add my TOD')->call('openTodForm')->assertSet('todTeamId', null)->assertDispatched('drop-send-error')
            ->call('removeTod', $this->asha->id)->assertDontSee('please remove yours')->assertSee('No TOD yet');
        $this->assertSame(0, Tod::count());

        // Kept by the TL: not to be removed anymore
        $tod = Tod::create(['conversation_id' => $this->team->id, 'user_id' => $this->asha->id, 'day' => '2027-01-08', 'projects' => [['kind' => 'online', 'online_hours' => 8] + self::ONLINE]]);
        $page = $this->tab($this->ravi)->call('openTeamTodForm')->call('toggleTodPerson', $this->ravi->id)->call('saveTod')->assertHasNoErrors();
        $this->assertSame($this->ravi->id, $tod->fresh()->filled_by);
        $this->tab($this->asha)->assertDontSee('please remove yours')->call('removeTod', $this->asha->id);
        $this->assertSame(1, Tod::count());

        // Her TL writes it, so she adds none in another team either, and nobody waits for her there
        $other = $this->group('Second', true);
        $other->members()->detach($this->ravi->id);
        $nina = User::factory()->create(['name' => 'Nina', 'account_status' => 'active']);
        $other->members()->attach($nina->id, ['role' => 'member']);
        $this->tab($this->asha, $other)->assertDontSee('Add my TOD')->assertSee('Ravi (TL) adds your TOD.')->assertSee('Not added yet: Nina')->call('openTodForm')->assertSet('todTeamId', null);
        // Nina has no TL
        $this->tab($nina, $other)->assertSee('Add my TOD')->assertDontSee('(TL) adds')->call('openTodForm')->assertSet('todTeamId', $other->id);
    }

    public function test_only_the_people_under_a_team_lead_are_in_their_template(): void
    {
        $this->lead($this->ravi);
        [$nina, $omar, $zoya] = array_map(fn ($name) => User::factory()->create(['name' => $name, 'account_status' => 'active', 'is_tl' => $name === 'Omar']), ['Nina', 'Omar', 'Zoya']);
        foreach ([[$nina, null], [$omar, null], [$zoya, $omar->id]] as [$user, $tl]) $this->team->members()->attach($user->id, ['role' => 'member', 'tl_id' => $tl]);

        // Nina is under nobody: she adds her own, and no TL can
        $this->fill($this->tab($nina)->assertSee('Add my TOD')->assertDontSee('(TL) adds')->call('openTodForm'), 0, ['client' => 'Ninas client', 'online_hours' => '8'] + self::ONLINE)->call('saveTod')->assertHasNoErrors()->assertSee('Change my TOD');
        $page = $this->tab($this->ravi)->assertSee('Fill team TOD')->assertDontSee("removeTod({$nina->id})", false)->call('removeTod', $nina->id)
            ->call('openTeamTodForm')->call('toggleTodPerson', $nina->id)->call('toggleTodPerson', $zoya->id)->call('pickMissingTodPeople')->assertCount('todProjects', 2);
        foreach ([0, 1] as $i) $this->fill($page, $i, self::ONLINE + ['online_hours' => '8']);
        $page->set('todTeamNote', 'Note of Ravi')->call('saveTod')->assertHasNoErrors();
        $this->fill($this->tab($omar)->call('openTeamTodForm')->assertSet('todTeamNote', ''), 0, self::ONLINE + ['online_hours' => '9'])->set('todTeamNote', 'Note of Omar')->call('saveTod')->assertHasNoErrors();

        $this->ravi->update(['tl_level' => 2]);
        // One template for each TL with its own note and total, and those without a TL apart
        $this->tab($this->boss)->assertSee('Not added yet: Zoya')->assertSeeInOrder(['Team of Omar - TL-1', 'Note of Omar', '<strong>9 hours', 'Team of Ravi - TL-2', '<h3>Ravi', '<h3>Asha', 'Note of Ravi', '<strong>16 hours', 'Developer', '<h3>Nina', 'Ninas client', '<strong>8 hours'], false);
        $this->tab($zoya)->assertDontSee('Add my TOD')->assertSee('Omar (TL) adds your TOD.');
        // A TL who can not sign in anymore holds nobody up
        $omar->update(['account_status' => 'suspended']);
        $this->tab($zoya)->assertSee('Add my TOD');
    }

    public function test_a_team_lead_can_be_in_the_template_of_another_team_lead(): void
    {
        $this->lead($this->ravi);
        $nina = User::factory()->create(['name' => 'Nina', 'account_status' => 'active']);
        $this->team->members()->attach($nina->id, ['role' => 'member', 'tl_id' => $this->asha->id]);
        $this->asha->forceFill(['is_tl' => true, 'tl_level' => 3])->save();   // still under Ravi

        // Ravi writes the TOD of Asha, who is a TL herself
        $page = $this->tab($this->ravi)->call('openTeamTodForm')->call('pickMissingTodPeople')->assertCount('todProjects', 2);
        foreach ([0, 1] as $i) $this->fill($page, $i, self::ONLINE + ['online_hours' => '8']);
        $page->call('saveTod')->assertHasNoErrors()->assertSeeInOrder(['Team of Ravi - TL-1', '<h3>Ravi', '<h3>Asha', '<strong>16 hours'], false)->assertDontSee('Team of Asha');

        // Asha writes that of her people; hers stays with Ravi
        $page = $this->tab($this->asha)->assertSee('Ravi (TL) can add your TOD, or you add it yourself.')->assertDontSee('please remove yours')->assertSee('Fill team TOD')->call('removeTod', $this->asha->id)->call('openTeamTodForm')->assertSet('todPeople', [])->assertSee('added by Ravi')->call('pickMissingTodPeople')->assertCount('todProjects', 1);
        $this->fill($page, 0, self::ONLINE + ['online_hours' => '9'])->call('saveTod')->assertHasNoErrors()
            ->assertSeeInOrder(['Team of Ravi - TL-1', '<h3>Asha', 'Team of Asha - TL-3', '<h3>Nina', '<strong>9 hours'], false);
        $this->assertSame($this->ravi->id, Tod::where('user_id', $this->asha->id)->sole()->filled_by);

        // It is up to her: she can also write her own, and then Ravi leaves it alone
        $page->call('openTeamTodForm')->assertCount('todProjects', 1)->call('toggleTodPerson', $this->asha->id)->call('saveTod')->assertHasNoErrors();
        $this->assertSame($this->asha->id, Tod::where('user_id', $this->asha->id)->sole()->filled_by);
        $this->tab($this->asha)->assertDontSee('please remove yours');
        $this->tab($this->ravi)->call('openTeamTodForm')->assertCount('todProjects', 1)->assertSee('added by Asha')->call('saveTod')->assertHasNoErrors();
        $this->assertSame($this->asha->id, Tod::where('user_id', $this->asha->id)->sole()->filled_by);
    }

    public function test_offline_work_can_have_a_client_too(): void
    {
        $page = $this->tab($this->ravi)->call('openTodForm')->call('setTodKind', 0, 'offline');
        $this->fill($page, 0, ['client' => 'Malik Plain', 'upwork' => 'Anil', 'offline_project' => 'Fixed site', 'offline_task' => 'Check it', 'offline_hours' => '8'])->call('saveTod')->assertHasNoErrors()
            ->assertSee('<dt>Client name:</dt><dd>Malik Plain</dd>', false)->assertSee('<dt>Project name:</dt><dd>Fixed site</dd>', false)->assertSee('<dt>Upwork:</dt><dd>Anil</dd>', false)->assertDontSee('tod-kind--online', false);
        $report = new \App\Services\TodReport(now()->subDay(), now()->addDay());
        $this->assertSame(['Malik Plain', false, ['Fixed site'], 8.0], array_values(\Illuminate\Support\Arr::only($report->clients()[0], ['name', 'offline_only', 'projects', 'offline'])));
        $this->assertCount(0, $report->upwork());
    }

    public function test_nobody_has_to_add_a_tod_on_a_day_off(): void
    {
        $this->travelTo('2027-01-09 19:05');   // a Saturday
        $this->tab($this->ravi)->assertSee('No TOD yet')->assertSee('Add my TOD')->assertDontSee('Not added yet');
    }
}
