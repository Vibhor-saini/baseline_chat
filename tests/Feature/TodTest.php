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
        $this->fill($page, 1, ['offline_project' => 'Office site', 'offline_task' => "Banner\nFooter", 'offline_hours' => '3.5', 'client' => 'left from before'])
            ->call('saveTod')->assertHasNoErrors()->assertSet('todTeamId', null)->assertSee('Change my TOD');

        $this->assertEquals([
            ['kind' => 'online'] + self::ONLINE + ['online_hours' => 4.5, 'offline_project' => null, 'offline_hours' => null, 'offline_task' => null],
            ['kind' => 'offline', 'offline_project' => 'Office site', 'offline_task' => "Banner\nFooter", 'offline_hours' => 3.5],
        ], Tod::sole()->projects);
        $this->assertSame(['Ravi added the TOD'], Message::where('type', 'system')->pluck('body')->all());
        Event::assertDispatched(ConversationUpdated::class, fn ($e) => $e->userId === $this->asha->id);

        foreach ([$this->asha, $this->boss] as $user) {
            $this->tab($user)->assertSee('Fix the cart')->assertSee('Office site')->assertSee('Online 4.5h · Offline 3.5h')
                ->assertSee('Not added yet: Asha')->assertDontSee('Not added yet: Asha, Ravi')->assertDontSee('left from before');
        }
    }

    public function test_one_project_billed_both_ways_and_changed_later(): void
    {
        $page = $this->tab($this->ravi)->call('openTodForm')->call('setTodKind', 0, 'both');
        $this->fill($page, 0, self::ONLINE + ['offline_task' => 'Extra pages', 'offline_hours' => '8'])->call('saveTod')->assertHasNoErrors()->assertSee('Both');
        $this->assertSame('Shop site', Tod::sole()->projects[0]['offline_project']);
        $this->assertNull(Tod::sole()->projects[0]['online_hours']);

        $page->call('openTodForm')->assertSet('todProjects.0.online_task', 'Fix the cart')
            ->set('todProjects.0.online_hours', '5')->set('todProjects.0.offline_hours', '3')->call('saveTod')->assertSee('Online 5h · Offline 3h');
        $this->assertSame(1, Tod::count());
        $this->assertSame(1, Message::where('type', 'system')->count());
    }

    public function test_an_online_project_can_have_offline_billing_too(): void
    {
        $page = $this->tab($this->ravi)->call('openTodForm')->assertSee('(if any)');
        $this->fill($page, 0, self::ONLINE + ['online_hours' => '6', 'offline_hours' => '2', 'offline_task' => 'Client call'])
            ->call('saveTod')->assertHasNoErrors()->assertSee('Online 6h · Offline 2h')->assertSee('Client call');

        $page->call('openTodForm')->set('todProjects.0.offline_hours', 'two')->call('saveTod')->assertHasErrors('todProjects.0.offline_hours')
            ->set('todProjects.0.online_hours', '8')->set('todProjects.0.offline_hours', '')->set('todProjects.0.offline_task', '')->call('saveTod')->assertHasNoErrors()
            ->assertDontSee('Offline project name')->assertDontSee('Offline hours')->assertDontSee('Offline task');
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
            ->assertSeeInOrder(['Upwork ID name', 'Online hours', 'Online task', 'Offline project name', 'Offline hours', 'Offline task']);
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
}
