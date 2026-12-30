<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Tod;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The TODs of some days, added up per person, client and Upwork ID.
 * The caller decides whose TODs may be seen: $userId null is everyone.
 */
class TodReport
{
    /** @var Collection<int, array> one item per project of a TOD, newest day first */
    public readonly Collection $rows;

    /** Every client in these days, also when one is picked: key => name */
    public readonly Collection $clientNames;

    public function __construct(
        private CarbonInterface $from,
        private CarbonInterface $to,
        private ?int $teamId = null,
        private ?int $userId = null,
        public readonly string $client = '',
    ) {
        $all = $this->tods()->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->with('user:id,name,profile_image')->orderByDesc('day')->orderByDesc('id')->get()
            ->flatMap(function (Tod $tod) {
                $day = $tod->day->toDateString();   // once for each TOD: reading a date is slow

                return array_map(function ($project) use ($tod, $day) {
                    $offlineOnly = ($project['kind'] ?? '') === 'offline' && blank($project['client'] ?? null);
                    $name        = Str::squish((string) ($project[$offlineOnly ? 'offline_project' : 'client'] ?? ''));

                    return array_merge(array_fill_keys(array_keys(Tod::FIELDS), null), $project, [
                        'tod'           => $tod,
                        'day'           => $day,
                        'client_key'    => ($offlineOnly ? 'offline:' : 'client:') . self::key($name),
                        'client_name'   => $name,
                        'offline_only'  => $offlineOnly,
                        'online_hours'  => (float) ($project['online_hours'] ?? 0),
                        'offline_hours' => (float) ($project['offline_hours'] ?? 0),
                    ]);
                }, $tod->projects);
            })->values()->toBase();

        $spelling = self::spelling($all->pluck('client_name'));
        $all      = $all->map(fn ($row) => ['client_name' => $spelling[self::key($row['client_name'])]] + $row);

        $this->clientNames = $all->unique('client_key')
            ->mapWithKeys(fn ($row) => [$row['client_key'] => $row['client_name'] . ($row['offline_only'] ? ' (offline project)' : '')])
            ->sort(SORT_NATURAL | SORT_FLAG_CASE);
        $this->rows = $client === '' ? $all : $all->where('client_key', $client)->values();
    }

    /** "Meera  Textiles" and "meera textiles" are the same client. */
    private static function key(string $name): string
    {
        return mb_strtolower($name);
    }

    /** The way most people type each name, with capitals when it is equal: key => name */
    private static function spelling(Collection $names): array
    {
        return $names->countBy(fn ($name) => Str::squish((string) $name))
            ->map(fn ($times, $name) => ['name' => (string) $name, 'times' => $times, 'capitals' => preg_match_all('/\p{Lu}/u', (string) $name)])
            ->sortBy([['times', 'asc'], ['capitals', 'asc']])->mapWithKeys(fn ($of) => [self::key($of['name']) => $of['name']])->all();
    }

    /** @return array{online: float, offline: float, total: float} */
    public static function hours(Collection $rows): array
    {
        $online  = round($rows->sum('online_hours'), 2);
        $offline = round($rows->sum('offline_hours'), 2);

        return ['online' => $online, 'offline' => $offline, 'total' => round($online + $offline, 2)];
    }

    /** One item per person, by name: ['user', 'days', 'missing' => ['Y-m-d', …], hours…] */
    public function people(): Collection
    {
        $missing = $this->missing();
        $rows    = $this->rows->groupBy(fn ($row) => $row['tod']->user_id);
        $users   = $rows->map(fn ($of) => $of[0]['tod']->user)->union($missing->map(fn ($of) => $of['user']));

        return $users->map(fn ($user, $id) => [
            'user'    => $user,
            'days'    => $rows->get($id, collect())->unique('day')->count(),
            'missing' => $missing[$id]['days'] ?? [],
        ] + self::hours($rows->get($id, collect())))->sortBy(fn ($person) => mb_strtolower($person['user']->name))->values();
    }

    /**
     * Every project of every day, and a line for each day someone added no TOD, newest first:
     * ['day' => 'Y-m-d', 'user', 'row' => ?array]
     */
    public function details(): Collection
    {
        $missed = $this->missing()->flatMap(fn ($of) => array_map(fn ($day) => ['day' => $day, 'user' => $of['user'], 'row' => null], $of['days']));

        return $this->rows->map(fn ($row) => ['day' => $row['day'], 'user' => $row['tod']->user, 'row' => $row])
            ->concat($missed)->sortByDesc('day')->values();
    }

    /** One item per client, most hours first: ['name', 'offline_only', 'projects', 'people', hours…] */
    public function clients(): Collection
    {
        return $this->rows->groupBy('client_key')->map(fn ($rows) => [
            'name'         => $rows[0]['client_name'],
            'offline_only' => $rows[0]['offline_only'],
            'projects'     => $rows[0]['offline_only'] ? [] : self::names($rows->map(fn ($row) => $row['project'] ?? $row['offline_project'])),
            'people'       => self::names($rows->map(fn ($row) => $row['tod']->user->name)),
        ] + self::hours($rows))->sortByDesc('total')->values();
    }

    /** One item per Upwork ID, most hours first. Offline work has none. */
    public function upwork(): Collection
    {
        $rows     = $this->rows->where('kind', '!=', 'offline');
        $spelling = self::spelling($rows->pluck('upwork'));

        return $rows->groupBy(fn ($row) => self::key(Str::squish((string) $row['upwork'])))->map(fn ($rows, $key) => [
            'name'    => $spelling[$key],
            'clients' => self::names($rows->pluck('client_name')),
            'people'  => self::names($rows->map(fn ($row) => $row['tod']->user->name)),
            'online'  => round($rows->sum('online_hours'), 2),
        ])->sortByDesc('online')->values();
    }

    /** The whole report as an Excel file, one sheet per part. */
    public function excel(bool $withPeople): string
    {
        $all    = self::hours($this->rows);
        $people = $this->people();
        $dates  = fn ($days) => implode(', ', array_map(fn ($day) => Carbon::parse($day)->format('j M Y'), $days));
        $sheets = [];

        if ($withPeople) $sheets['People'] = [
            ['Name', 'Days with TOD', 'Online hours', 'Offline hours', 'Total hours', 'Days not filled', 'Not filled on'],
            ...$people->map(fn ($p) => [$p['user']->name, $p['days'], $p['online'], $p['offline'], $p['total'], count($p['missing']), $dates($p['missing'])]),
            ['Total', null, $all['online'], $all['offline'], $all['total'], $people->sum(fn ($p) => count($p['missing']))],
        ];
        $sheets['Clients'] = [
            ['Client', 'Projects', 'People', 'Online hours', 'Offline hours', 'Total hours'],
            ...$this->clients()->map(fn ($c) => [$c['name'] . ($c['offline_only'] ? ' (offline project)' : ''), implode(', ', $c['projects']), implode(', ', $c['people']), $c['online'], $c['offline'], $c['total']]),
            ['Total', null, null, $all['online'], $all['offline'], $all['total']],
        ];
        $sheets['Upwork IDs'] = [
            ['Upwork ID', 'Clients', 'People', 'Online hours'],
            ...$this->upwork()->map(fn ($u) => [$u['name'], implode(', ', $u['clients']), implode(', ', $u['people']), $u['online']]),
        ];
        $sheets['Details'] = [
            ['Date', 'Name', 'Team', ...array_column(Tod::FIELDS, 0)],
            ...$this->details()->map(fn ($line) => ! ($row = $line['row']) ? [Carbon::parse($line['day']), $line['user']->name, null, 'Not filled'] : [
                $row['tod']->day, $row['tod']->user->name, $this->teamName($row['tod']->conversation_id),
                ...array_map(fn ($field) => str_ends_with($field, '_hours') ? ($row[$field] ?: null) : $row[$field], array_keys(Tod::FIELDS)),
            ]),
        ];

        return Xlsx::make($sheets);
    }

    /**
     * The people of the teams and the days they added no TOD: user id => ['user', 'days'].
     * A day counts when someone in the team did add one, so holidays don't. Saturdays,
     * Sundays, today, and the days before someone joined don't count either.
     * Nobody when a client is picked: who missed a day says nothing about one client.
     */
    private function missing(): Collection
    {
        return $this->missing ??= $this->client === '' ? $this->findMissing() : collect();
    }

    private ?Collection $missing = null;

    private function findMissing(): Collection
    {
        $teams = Conversation::where('is_team', true)->when($this->teamId, fn ($q) => $q->whereKey($this->teamId))
            ->with(['members' => fn ($q) => $q->canSignIn()->needsTod()->when($this->userId, fn ($q) => $q->whereKey($this->userId))])->get();
        $added = $this->tods()->toBase()->get(['conversation_id', 'user_id', 'day'])
            ->map(fn ($tod) => [(int) $tod->conversation_id, (int) $tod->user_id, substr($tod->day, 0, 10)]);
        $done  = $added->mapWithKeys(fn ($tod) => ["$tod[1] $tod[2]" => true]);
        $days  = $added->groupBy(0)->map(fn ($tods) => $tods->pluck(2)->unique()
            ->filter(fn ($day) => $day < Tod::today() && ! Tod::isDayOff($day)));

        $people = [];
        foreach ($teams as $team) {
            foreach ($team->members as $user) {
                $people[$user->id] ??= ['user' => $user, 'days' => []];
                $joined = $user->pivot->created_at?->toDateString() ?? '';
                foreach ($days[$team->id] ?? [] as $day) {
                    if ($day >= $joined && ! isset($done["$user->id $day"])) $people[$user->id]['days'][$day] = $day;
                }
            }
        }

        return collect($people)->map(function ($person) {
            sort($person['days']);
            return $person;
        });
    }

    private function tods()
    {
        return Tod::where('day', '>=', $this->from->toDateString())->where('day', '<', $this->to->copy()->addDay()->toDateString())
            ->when($this->teamId, fn ($q) => $q->where('conversation_id', $this->teamId));
    }

    private ?Collection $teamNames = null;

    /** Hours in a team that was deleted later still count. */
    public function teamName(int $id): string
    {
        $this->teamNames ??= Conversation::withTrashed()->whereKey($this->rows->map(fn ($row) => $row['tod']->conversation_id)->unique()->all())->pluck('name', 'id');

        return (string) $this->teamNames->get($id);
    }

    /** @return list<string> each name once, however it is typed */
    private static function names(Collection $names): array
    {
        return $names->map(fn ($name) => Str::squish((string) $name))->filter(fn ($name) => $name !== '')
            ->unique(fn ($name) => self::key($name))->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }
}
