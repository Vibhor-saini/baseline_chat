<?php

namespace App\Livewire;

use App\Models\Conversation;
use App\Models\Tod;
use App\Models\User;
use App\Services\TodReport as Report;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Component;
use Livewire\WithPagination;

/** Hours from the TODs, added up. Admins see everyone, the others only themselves. */
class TodReport extends Component
{
    use WithPagination;

    public const PERIODS = ['week' => 'This week', 'last-week' => 'Last week', 'month' => 'This month', 'last-month' => 'Last month', 'custom' => 'Choose dates'];

    public const TABS = ['people' => 'People', 'clients' => 'Clients', 'upwork' => 'Upwork IDs', 'details' => 'Details'];

    /** The longest report, in days. */
    private const MAX_DAYS = 366;

    private const PER_PAGE = 25;

    public string $period = 'month';
    public string $from   = '';
    public string $to     = '';
    public string $team   = '';
    public string $person = '';
    public string $client = '';
    public string $tab    = '';

    public function updated(string $property): void
    {
        if ($property === 'period' && $this->period === 'custom' && $this->from === '') {
            $this->from = CarbonImmutable::parse(Tod::today())->startOfMonth()->toDateString();
            $this->to   = Tod::today();
        }
        $this->resetPage();
    }

    public function showTab(string $tab): void
    {
        $this->tab = $tab;
        $this->resetPage();
    }

    public function clear(): void
    {
        $this->reset('period', 'from', 'to', 'team', 'person', 'client');
        $this->resetPage();
    }

    public function download()
    {
        [$from, $to] = $this->days();
        $excel = $this->report()->excel($this->seesAll());

        return response()->streamDownload(fn () => print($excel), "tod-report-{$from->toDateString()}-to-{$to->toDateString()}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function render()
    {
        $teams  = $this->teams();
        $people = $this->seesAll() ? User::where('is_admin', false)->orWhereIn('id', Tod::select('user_id'))->orderBy('name')->pluck('name', 'id') : collect();
        // A choice that is no longer in its list is no choice
        if (! $teams->has($this->team)) $this->team = '';
        if (! $people->has($this->person)) $this->person = '';
        $report = $this->report();
        if ($this->client !== '' && ! $report->clientNames->has($this->client)) {
            $this->client = '';
            $report = $this->report();
        }

        $tabs = $this->seesAll() ? self::TABS : array_diff_key(self::TABS, ['people' => 1]);
        if (! isset($tabs[$this->tab])) $this->tab = array_key_first($tabs);
        [$from, $to] = $this->days();
        $page  = $this->getPage();
        $lines = $this->tab === 'details' ? $report->details() : collect();

        return view('livewire.tod-report', [
            'seesAll' => $this->seesAll(),
            'tabs'    => $tabs,
            'teams'   => $teams,
            'persons' => $people,
            'report'  => $report,
            'hours'   => Report::hours($report->rows),
            'people'  => $report->people(),
            'details' => new LengthAwarePaginator($lines->forPage($page, self::PER_PAGE), $lines->count(), self::PER_PAGE, $page),
            'dates'   => $from->format($from->year === $to->year ? 'j M' : 'j M Y') . ' to ' . $to->format('j M Y'),
        ]);
    }

    /** Asked again on every request, also for the download. */
    private function seesAll(): bool
    {
        return (bool) auth()->user()->is_admin;
    }

    private function report(): Report
    {
        [$from, $to] = $this->days();

        return new Report($from, $to, (int) $this->team ?: null, $this->seesAll() ? ((int) $this->person ?: null) : auth()->id(), $this->client);
    }

    /** The teams to choose from: all that have or had a TOD, or mine. */
    private function teams()
    {
        return Conversation::withTrashed()->where('is_team', true)
            ->whereIn('id', Tod::select('conversation_id')->when(! $this->seesAll(), fn ($q) => $q->where('user_id', auth()->id())))
            ->orderBy('name')->get(['id', 'name', 'deleted_at'])
            ->mapWithKeys(fn ($team) => [$team->id => $team->name . ($team->trashed() ? ' (deleted)' : '')]);
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function days(): array
    {
        $today = CarbonImmutable::parse(Tod::today());
        if ($this->period === 'custom') {
            $typed = array_map(fn ($day) => rescue(fn () => CarbonImmutable::createFromFormat('!Y-m-d', $day), null, false) ?: $today, [$this->from, $this->to]);
            $to    = max($typed)->min($today);

            return [min($typed)->min($to)->max($to->subDays(self::MAX_DAYS - 1)), $to];
        }

        return match ($this->period) {
            'week'       => [$today->startOfWeek(), $today],
            'last-week'  => [$today->subWeek()->startOfWeek(), $today->subWeek()->endOfWeek()->startOfDay()],
            'last-month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            default      => [$today->startOfMonth(), $today],
        };
    }
}
