<?php

namespace Tests\Feature;

use App\Livewire\TodReport;
use App\Models\Conversation;
use App\Models\Tod;
use App\Models\User;
use App\Services\Xlsx;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TodReportTest extends TestCase
{
    use RefreshDatabase;

    private User $boss;
    private User $asha;
    private User $ravi;
    private Conversation $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2027-01-01 10:00');
        [$this->boss, $this->asha, $this->ravi] = array_map(fn ($name) => User::factory()->create(
            ['name' => $name, 'is_admin' => $name === 'Boss', 'account_status' => 'active']), ['Boss', 'Asha', 'Ravi']);
        $this->team = $this->team('Avengers', [$this->boss, $this->asha, $this->ravi]);
        $this->travelTo('2027-01-13 19:00');   // a Wednesday
    }

    private function team(string $name, array $people): Conversation
    {
        $team = Conversation::create(['is_group' => true, 'name' => $name, 'status' => 'accepted', 'last_message_at' => now()]);
        $team->forceFill(['is_team' => true])->save();
        foreach ($people as $user) $team->members()->attach($user->id, ['role' => 'member']);

        return $team;
    }

    private function online(string $client, float $online, float $offline = 0, string $upwork = 'Baseline Dev'): array
    {
        return ['kind' => 'online', 'client' => $client, 'project' => 'Shop site', 'upwork' => $upwork, 'online_hours' => $online, 'online_task' => 'Fix the cart',
            'offline_project' => $offline ? 'Banner' : null, 'offline_hours' => $offline ?: null, 'offline_task' => $offline ? 'Draw it' : null];
    }

    private function offline(string $project, float $hours): array
    {
        return ['kind' => 'offline', 'offline_project' => $project, 'offline_hours' => $hours, 'offline_task' => 'Office work'];
    }

    private function tod(User $user, string $day, array $projects, ?Conversation $team = null): void
    {
        Tod::create(['conversation_id' => ($team ?? $this->team)->id, 'user_id' => $user->id, 'day' => $day, 'projects' => $projects]);
    }

    private function sample(): void
    {
        $this->tod($this->ravi, '2027-01-11', [$this->online('Meera Textiles', 5, 1.5), $this->offline('Office site', 2)]);
        $this->tod($this->ravi, '2027-01-12', [$this->online('meera  textiles', 8, 0, 'baseline dev')]);
        $this->tod($this->asha, '2027-01-12', [$this->online('Sharma', 8, 0, 'Asha Pro')]);
        $this->tod($this->ravi, '2027-01-10', [$this->offline('Office site', 5)]);   // a Sunday
        $this->tod($this->ravi, '2027-01-09', [$this->offline('Office site', 3)]);   // a Saturday
        $this->tod($this->ravi, '2026-12-31', [$this->online('Old client', 8)]);
    }

    public function test_an_admin_sees_the_hours_per_person_client_and_upwork_id(): void
    {
        $this->sample();
        $page = Livewire::actingAs($this->boss)->test(TodReport::class)->assertSee('1 Jan to 13 Jan 2027')
            ->assertViewHas('hours', ['online' => 21.0, 'offline' => 11.5, 'total' => 32.5]);

        // Asha missed Monday. Not the weekend, and not today. The admin doesn't have to add one.
        $this->assertSame([['Asha', 1, 8.0, ['2027-01-11']], ['Ravi', 4, 24.5, []]],
            $page->viewData('people')->map(fn ($p) => [$p['user']->name, $p['days'], $p['total'], $p['missing']])->all());

        // The same client typed in two ways is one client
        $this->assertSame([['Meera Textiles', 14.5, ['Ravi']], ['Office site', 10.0, ['Ravi']], ['Sharma', 8.0, ['Asha']]],
            $page->viewData('report')->clients()->map(fn ($c) => [$c['name'], $c['total'], $c['people']])->all());
        $this->assertSame([['Baseline Dev', 13.0], ['Asha Pro', 8.0]],
            $page->viewData('report')->upwork()->map(fn ($u) => [$u['name'], $u['online']])->all());

        // The missed day has its own line between the others, also in the Excel file
        $lines = $page->viewData('report')->details();
        $this->assertSame([['2027-01-11', 'Asha']], $lines->whereNull('row')->map(fn ($l) => [$l['day'], $l['user']->name])->values()->all());
        $this->assertSame($lines->pluck('day')->sortDesc()->values()->all(), $lines->pluck('day')->all());
        $page->call('showTab', 'details')->assertSeeInOrder(['Tue, 12 Jan 2027', 'Mon, 11 Jan 2027', 'Not filled', 'Sun, 10 Jan 2027', 'Sat, 9 Jan 2027']);
        $this->assertStringContainsString('>Not filled</t>', $page->viewData('report')->excel(true));

        foreach (['clients' => 'Offline project', 'upwork' => 'Asha Pro', 'details' => 'Draw it', 'people' => '11 Jan'] as $tab => $text) {
            $page->call('showTab', $tab)->assertSet('tab', $tab)->assertSee($text);
        }
    }

    public function test_the_filters_and_the_periods(): void
    {
        $this->sample();
        $page  = Livewire::actingAs($this->boss)->test(TodReport::class);
        $total = fn ($page) => $page->viewData('hours')['total'];

        foreach (['week' => 24.5, 'last-week' => 8.0, 'last-month' => 8.0, 'month' => 32.5] as $period => $hours) {
            $this->assertSame($hours, $total($page->set('period', $period)), $period);
        }
        $this->assertSame(8.0, $total($page->set('person', (string) $this->asha->id)));
        $this->assertSame(14.5, $total($page->set('person', '')->set('client', 'client:meera textiles')));
        // A client says nothing about who missed a day, and is dropped when it isn't in the period
        $this->assertSame([[]], $page->viewData('people')->pluck('missing')->all());
        $page->call('showTab', 'details')->assertDontSee('Not filled')->set('period', 'last-month')->assertSet('client', '');

        // Dates the wrong way round, in the future, or no date at all
        $page->set('period', 'custom')->set('from', '2028-01-01')->set('to', '2027-01-12')->assertSee('12 Jan to 13 Jan 2027');
        $page->set('from', 'nonsense')->assertSee('12 Jan to 13 Jan 2027');
        $page->set('from', '2010-01-01')->assertSee('12 Jan 2026 to 12 Jan 2027')->call('clear')->assertSet('period', 'month')->assertSet('from', '');
    }

    public function test_someone_in_two_teams_or_new_or_suspended_is_not_missing(): void
    {
        $other = $this->team('Office', [$this->asha]);   // joined on the 13th
        $gone  = User::factory()->create(['name' => 'Gone', 'account_status' => 'suspended']);
        $this->team->members()->attach($gone->id, ['role' => 'member', 'created_at' => '2027-01-01']);
        $this->tod($this->ravi, '2027-01-12', [$this->offline('Office site', 8)]);
        $this->tod($this->asha, '2027-01-12', [$this->offline('Office site', 8)], $other);
        $new = User::factory()->create(['name' => 'New', 'account_status' => 'active']);
        $this->team->members()->attach($new->id, ['role' => 'member']);

        $page = Livewire::actingAs($this->boss)->test(TodReport::class);
        $this->assertSame(['Asha' => [], 'New' => [], 'Ravi' => []], $page->viewData('people')->mapWithKeys(fn ($p) => [$p['user']->name => $p['missing']])->all());

        // Hours of a team that was deleted still count
        $other->deleteForEveryone();
        $this->assertSame(16.0, $page->call('clear')->assertSee('Office (deleted)')->viewData('hours')['total']);
        $this->assertSame(8.0, $page->set('team', (string) $other->id)->viewData('hours')['total']);
    }

    public function test_a_member_only_gets_their_own_hours(): void
    {
        $this->sample();
        $this->actingAs($this->asha)->get('/tod-report')->assertOk()->assertSee('My TOD report')->assertDontSee('Ravi')->assertDontSee('class="admin-tabs"', false);

        $page = Livewire::actingAs($this->asha)->test(TodReport::class)->set('person', (string) $this->ravi->id)->call('showTab', 'people')
            ->assertSet('person', '')->assertSet('tab', 'clients')->assertSee('11 Jan')->assertDontSee('eera')->assertViewHas('hours', ['online' => 8.0, 'offline' => 0.0, 'total' => 8.0]);

        $excel = base64_decode($page->set('person', (string) $this->ravi->id)->call('download')->effects['download']['content']);
        $this->assertStringContainsString('Sharma', $excel);
        $this->assertStringNotContainsString('eera', $excel);
        $this->assertStringNotContainsString('name="People"', $excel);

        auth()->logout();
        $this->get('/tod-report')->assertRedirect();
    }

    public function test_the_excel_file(): void
    {
        $this->tod($this->ravi, '2027-01-12', [$this->online('=1+1 <b> & "co"', 7.5, 1) + ['note' => 'Client on hold']]);
        $page = Livewire::actingAs($this->boss)->test(TodReport::class)->call('download')->assertFileDownloaded('tod-report-2027-01-01-to-2027-01-13.xlsx');
        $excel = base64_decode($page->effects['download']['content']);

        $this->assertStringStartsWith("PK\x03\x04", $excel);
        foreach (['People', 'Clients', 'Upwork IDs', 'Details'] as $sheet) $this->assertStringContainsString("<sheet name=\"$sheet\"", $excel);
        $this->assertStringContainsString('>=1+1 &lt;b&gt; &amp; &quot;co&quot;</t>', $excel);   // text, never a formula
        $this->assertStringNotContainsString('<f>', $excel);
        $this->assertStringContainsString('<c r="A2" s="2"><v>46399</v></c>', $excel);   // 12 January 2027
        $this->assertStringContainsString('<v>7.5</v>', $excel);
        $this->assertStringContainsString('>Note</t>', $excel);
        $this->assertStringContainsString('>Client on hold</t>', $excel);
        $page->call('showTab', 'details')->assertSeeInOrder(['Note:', 'Client on hold']);

        // Broken characters and columns after Z
        $wide = Xlsx::make(['Wide' => [array_fill(0, 28, "a\x00\xFF")]]);
        $this->assertStringContainsString('r="AB1"', $wide);
        $this->assertStringNotContainsString("a\x00", substr($wide, strpos($wide, '<sheetData>')));
    }
}
