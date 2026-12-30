<?php

namespace App\Livewire\Chat;

use App\Models\Conversation;
use App\Models\Tod;
use App\Models\TodNote;
use App\Models\User;
use App\Services\TodLeads;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * The TOD tab of a team: a team lead (TL) writes the tasks of the day of the people under
 * them. Everyone else adds their own. The whole team sees them all.
 */
trait ManagesTods
{
    /** The team I'm filling in the form for, null when it is closed. */
    #[Locked] public ?int $todTeamId = null;
    #[Locked] public string $todFormDay = '';

    /** The form is for the people of a team lead, not only for myself. */
    #[Locked] public bool $todForTeam = false;

    /** Who the form is for: [['id', 'on' => chosen now, 'seen' => their TOD when it was opened], …] */
    #[Locked] public array $todPeople = [];

    /** What is typed in the form, one item per project (see Tod::FIELDS), 'for' is the id of the person. */
    public array $todProjects = [];

    /** "Please note" under the TOD of the team, written by the team lead. */
    public string $todTeamNote = '';

    /** The day on screen, empty for today. */
    #[Locked] public string $todDay = '';

    /** The same day in the date box, never empty. */
    public string $todDate = '';

    /** ['day' => 'Y-m-d', 'mine' => ?Tod, 'all' => [Tod, …], 'missing' => [names], 'notes' => [team lead => text]] */
    #[Computed]
    public function tods(): array
    {
        $team = $this->todTeam();
        $day  = $this->todDay ?: Tod::today();
        if (! $team) return ['day' => $day, 'mine' => null, 'all' => [], 'missing' => [], 'notes' => []];

        $all = Tod::where('conversation_id', $team->id)->whereDate('day', $day)->with('user:id,name,profile_image')
            ->oldest('id')->get();
        // App admins look at the list, they don't have to be on it
        $missing = $day !== Tod::today() || Tod::isDayOff($day) ? [] : User::canSignIn()->needsTod()
            ->whereKey(array_diff($team->recipientIds(0), $all->pluck('user_id')->all()))->orderBy('name')->pluck('name', 'id')->all();
        // Nobody waits here for people whose TL writes their TOD in another team
        $ids     = array_keys($missing);
        $missing = array_diff_key($missing, array_diff_key(TodLeads::of($ids), TodLeads::of($ids, $team->id)));

        return ['day' => $day, 'mine' => $all->firstWhere('user_id', auth()->id()), 'all' => $all->all(), 'missing' => array_values($missing),
            'notes' => TodNote::where('conversation_id', $team->id)->whereDate('day', $day)->whereNotNull('lead_id')->pluck('note', 'lead_id')->all()];
    }

    public function showTodDay(string $day): void
    {
        $date  = rescue(fn () => Carbon::createFromFormat('!Y-m-d', $day), null, false);
        $today = Tod::today();
        $this->todDay = $date && $date->format('Y-m-d') === $day && $day < $today ? $day : '';
        unset($this->tods, $this->todSheets);
    }

    public function updatedTodDate(): void
    {
        $this->showTodDay($this->todDate);
    }

    public function renderingManagesTods(): void
    {
        $this->todDate = $this->todDay ?: Tod::today();
    }

    /* ── The form ────────────────────────────────────────────────────── */

    /** @return array<int, string> the team leads of this team, id => name */
    #[Computed]
    public function todLeads(): array
    {
        return $this->todTeam()?->members()->canSignIn()->where('is_tl', true)->orderBy('users.name')->pluck('users.name', 'users.id')->all() ?? [];
    }

    /** @return string[] the team leads who write my TOD, in any of my teams. A team lead can have one too. */
    #[Computed]
    public function myTodLeads(): array
    {
        return TodLeads::of([auth()->id()])[auth()->id()] ?? [];
    }

    /** @return int[] me and the people under me in this team, when I am a team lead */
    #[Computed]
    public function myTodPeople(): array
    {
        return $this->leadsTodTeam() ? [auth()->id(), ...TodLeads::people($this->todTeam()->id, auth()->id())] : [];
    }

    /**
     * The TODs of the day as they are shown: one sheet per team lead with the people under them,
     * then one for everyone who adds their own.
     * @return array [['title' => ?string, 'tods' => [Tod, …], 'note' => ?string], …]
     */
    #[Computed]
    public function todSheets(): array
    {
        $notes  = $this->tods['notes'];
        $sheets = collect($this->tods['all'])->groupBy(fn ($tod) => $tod->filled_by ?? $tod->user_id);
        [$teams, $own] = $sheets->partition(fn ($tods, $id) => isset($this->todLeads[$id]) || isset($notes[$id]) || $tods->contains(fn ($tod) => $tod->user_id !== $id));

        // The people of a TL who left the team or is no TL anymore stay together
        $leads  = User::whereKey($teams->keys())->get(['id', 'name', 'tl_level'])->keyBy('id');
        $result = $teams->map(fn ($tods, $id) => [
            'title' => 'Team of ' . (isset($leads[$id]) ? $leads[$id]->name . ' - ' . $leads[$id]->tlName() : 'someone who left'),
            'level' => $leads[$id]->tl_level ?? 9,
            'tods'  => $tods->sortBy(fn ($tod) => $tod->user_id === $id ? 0 : $tod->id)->values()->all(),
            'note'  => $notes[$id] ?? null,
        ])->sortBy([['level', 'asc'], ['title', 'asc']])->values()->all();
        if ($own->isNotEmpty()) $result[] = ['title' => $result ? 'Developer' : null, 'tods' => $own->flatten(1)->sortBy('id')->values()->all(), 'note' => null];

        return $result;
    }

    /** Somebody with a team lead never adds their own TOD, in no team. */
    private function refuseOwnTod(): bool
    {
        if (! $this->myTodLeads) return false;
        $this->dispatch('drop-send-error', message: 'Your TL, ' . implode(' or ', $this->myTodLeads) . ', adds your TOD. You don’t have to add it.');

        return true;
    }

    /** My own TOD of today, for someone without a team lead. */
    public function openTodForm(): void
    {
        if ($this->refuseOwnTod()) return;
        if ($this->startTodForm()) $this->pickTodPerson(auth()->id());
    }

    /** One form for everyone: a team lead chooses the people and writes their TODs. */
    public function openTeamTodForm(): void
    {
        if (! $this->leadsTodTeam() || ! $this->startTodForm()) return;

        $this->todForTeam  = true;
        $this->todTeamNote = (string) ($this->tods['notes'][auth()->id()] ?? '');
        // The whole template: me, unless my own TL writes mine, and everyone who already has a TOD today.
        // What another TL wrote stays with them, unless I choose that person myself.
        foreach ($this->todChoices as $userId => $person) if ($person['added'] ? ! $person['by'] : $userId === auth()->id() && $person['missing']) $this->pickTodPerson($userId);
    }

    /** The other team lead who wrote this TOD, if one did. */
    public function todByOther(Tod $tod): ?string
    {
        return $tod->filled_by === auth()->id() ? null : ($this->todLeads[$tod->filled_by] ?? null);
    }

    /** Does my team already have a TOD today that I look after? */
    public function hasTeamTod(): bool
    {
        return collect($this->tods['all'])->whereIn('user_id', $this->myTodPeople)->contains(fn ($tod) => ! $this->todByOther($tod));
    }

    /** Online hours of my people that are saved today but not in the form, for the total under it. */
    public function todOtherOnlineHours(): float
    {
        return (float) collect($this->tods['all'])->whereIn('user_id', $this->myTodPeople)->whereNotIn('user_id', $this->todPicked())
            ->reject(fn ($tod) => $this->todByOther($tod))->sum(fn ($tod) => $tod->hours('online'));
    }

    private function startTodForm(): bool
    {
        $team = $this->todTeam();
        if (! $team) return false;

        $this->closeTodForm();
        $this->showTodDay('');
        $this->todTeamId  = $team->id;
        $this->todFormDay = Tod::today();

        return true;
    }

    public function closeTodForm(): void
    {
        $this->reset('todTeamId', 'todProjects', 'todFormDay', 'todForTeam', 'todPeople', 'todTeamNote');
        $this->resetErrorBag();
    }

    /** The people a team lead can choose from: id => ['name', 'added' => has a TOD today,
     *  'by' => the other TL who wrote it, 'missing' => I still have to write it]. */
    #[Computed]
    public function todChoices(): array
    {
        $team = $this->todTeam();
        if (! $team || ! $this->todForTeam) return [];

        $added = Tod::where('conversation_id', $team->id)->whereDate('day', $this->todFormDay)->get(['id', 'user_id', 'filled_by'])->keyBy('user_id');
        $led   = (bool) TodLeads::of([auth()->id()], $team->id);

        return User::canSignIn()->whereKey($this->myTodPeople)->orderBy('name')->pluck('name', 'id')
            ->map(fn ($name, $id) => ['name' => $name, 'added' => $added->has($id), 'by' => $added->has($id) ? $this->todByOther($added[$id]) : null,
                'missing' => ! $added->has($id) && ! ($led && $id === auth()->id())])->all();
    }

    /** Take someone into the team form, or out of it. */
    public function toggleTodPerson(int $userId): void
    {
        $on = in_array($userId, $this->todPicked(), true);
        // Someone who left the team can still be taken out of the form
        if (! $on && ! isset($this->todChoices[$userId])) return;

        $on ? $this->dropTodPerson($userId) : $this->pickTodPerson($userId);
        $this->resetErrorBag();
    }

    /** Everyone who has no TOD today yet. */
    public function pickMissingTodPeople(): void
    {
        foreach ($this->todChoices as $userId => $person) {
            if ($person['missing'] && ! in_array($userId, $this->todPicked(), true)) $this->pickTodPerson($userId);
        }
        $this->resetErrorBag();
    }

    /** @return int[] who the form is for, in the order they were chosen */
    public function todPicked(): array
    {
        return array_column(array_filter($this->todPeople, fn ($person) => $person['on']), 'id');
    }

    /** Someone who is taken out keeps what was typed, for when it was a mistake. */
    private function dropTodPerson(int $userId): void
    {
        foreach ($this->todPeople as $i => $person) if ($person['id'] === $userId) $this->todPeople[$i]['on'] = false;
    }

    /** Their TOD of today, or a new one with the projects of the last one already in it. */
    private function pickTodPerson(int $userId): void
    {
        foreach ($this->todPeople as $i => $person) {
            if ($person['id'] !== $userId) continue;
            unset($this->todPeople[$i]);
            $this->todPeople = [...array_values($this->todPeople), ['on' => true] + $person];
            return;
        }

        $today = $this->todOf($userId);
        $last  = $today ?? Tod::where(['conversation_id' => $this->todTeamId, 'user_id' => $userId])->latest('day')->first();
        foreach ($last?->projects ?: [Tod::emptyProject()] as $project) {
            if (! $today) $project = array_diff_key($project, array_flip(['online_task', 'online_hours', 'offline_task', 'offline_hours', 'note']));
            $this->todProjects[] = ['for' => $userId] + array_map(fn ($value) => (string) $value, array_merge(Tod::emptyProject(), $project));
        }
        $this->todPeople[] = ['id' => $userId, 'on' => true, 'seen' => self::todMark($today)];
    }

    private function todOf(int $userId): ?Tod
    {
        return Tod::where(['conversation_id' => $this->todTeamId, 'user_id' => $userId])->whereDate('day', $this->todFormDay)->first();
    }

    /** Tells whether a TOD is still the one the form was opened with. */
    private static function todMark(?Tod $tod): string
    {
        return $tod ? md5(json_encode($tod->projects)) : '';
    }

    /** The projects in the form of one person, with their place in the list. */
    public function todProjectsOf(int $userId): array
    {
        return array_filter($this->todProjects, fn ($project) => is_array($project) && (int) ($project['for'] ?? 0) === $userId);
    }

    public function addTodProject(?int $userId = null): void
    {
        $userId ??= $this->todPicked()[0] ?? 0;
        if (in_array($userId, $this->todPicked(), true) && count($this->todProjectsOf($userId)) < Tod::MAX_PROJECTS) {
            $this->todProjects[] = ['for' => $userId] + Tod::emptyProject();
        }
    }

    public function removeTodProject(int $index): void
    {
        if (count($this->todProjectsOf((int) ($this->todProjects[$index]['for'] ?? 0))) < 2) return;
        unset($this->todProjects[$index]);
        $this->todProjects = array_values($this->todProjects);
        $this->resetErrorBag();
    }

    public function setTodKind(int $index, string $kind): void
    {
        if (isset($this->todProjects[$index], Tod::KINDS[$kind])) $this->todProjects[$index]['kind'] = $kind;
        $this->resetErrorBag();
    }

    public function saveTod(): void
    {
        $team = $this->todTeam();
        if (! $team || $this->todTeamId !== $team->id) return;

        $this->resetErrorBag();
        if ($this->todForTeam && ! $this->leadsTodTeam()) {
            throw ValidationException::withMessages(['todProjects' => 'You are not a TL in this team anymore, so this can not be saved.']);
        }
        // Somebody became the team lead while I was typing
        if (! $this->todForTeam && $this->refuseOwnTod()) return;
        if (mb_strlen($note = trim($this->todTeamNote)) > 1000) throw ValidationException::withMessages(['todTeamNote' => 'Keep it under 1000 characters.']);

        $me    = auth()->id();
        $added = $changed = [];
        $all   = $this->checkedTods();
        DB::transaction(function () use ($team, $all, $note, &$added, &$changed) {
            foreach ($all as $userId => $projects) {
                // The day the form was opened, also when it is saved after the day changed
                $tod = $this->todOf($userId) ?? new Tod(['conversation_id' => $team->id, 'user_id' => $userId, 'day' => $this->todFormDay]);
                $tod->projects = $projects;
                if ($tod->isDirty('projects')) $tod->exists ? $changed[] = $userId : $added[] = $userId;
                // Kept as it was: only the team lead stands for it now
                $tod->forceFill(['filled_by' => auth()->id()])->save();
            }
            if ($this->todForTeam) {
                $old = TodNote::where(['conversation_id' => $team->id, 'lead_id' => auth()->id()])->whereDate('day', $this->todFormDay)->first() ?? new TodNote(['conversation_id' => $team->id, 'lead_id' => auth()->id(), 'day' => $this->todFormDay]);
                $note !== '' ? $old->fill(['note' => $note])->save() : $old->delete();
            }
        });

        $this->closeTodForm();
        unset($this->tods, $this->todSheets);
        // Everyone sees who wrote it. Changing my own leaves no line.
        if ($added) $team->addSystemLine(auth()->user()->name . ' added the TOD' . ($added === [$me] ? '' : ' of ' . $this->todNames($added)), $me);
        $changed = array_diff($changed, [$me]);
        if ($changed) $team->addSystemLine(auth()->user()->name . ' changed the TOD of ' . $this->todNames($changed), $me);
        if ($added || $changed) unset($this->groupActivity);

        $this->refreshConversationData();
        $this->tellGroup($team);
    }

    /** Take a TOD of today away: a team lead that of their people, the others only one they wrote themselves. */
    public function removeTod(int $userId): void
    {
        $team = $this->todTeam();
        $tod  = $team ? Tod::where(['conversation_id' => $team->id, 'user_id' => $userId])->whereDate('day', Tod::today())->with('user')->first() : null;
        if (! $tod || ! $this->canRemoveTod($tod)) return;

        $tod->delete();
        unset($this->tods, $this->todSheets);
        $team->addSystemLine(auth()->user()->name . ' removed ' . ($userId === auth()->id() ? 'their TOD' : 'the TOD of ' . $tod->user->name), auth()->id());
        unset($this->groupActivity);
        $this->refreshConversationData();
        $this->tellGroup($team);
    }

    public function canRemoveTod(Tod $tod): bool
    {
        if ($tod->day->toDateString() !== Tod::today()) return false;
        if ($tod->user_id !== auth()->id()) return in_array($tod->user_id, $this->myTodPeople, true);

        // My own, unless my TL wrote it
        return in_array($tod->filled_by, [null, auth()->id()], true) || ($this->leadsTodTeam() && ! $this->todByOther($tod));
    }

    /** "Asha, Ravi and themselves" */
    private function todNames(array $userIds): string
    {
        $me = auth()->id();

        return User::whereKey(array_diff($userIds, [$me]))->orderBy('name')->pluck('name')
            ->when(in_array($me, $userIds, true), fn ($names) => $names->push('themselves'))->join(', ', ' and ');
    }

    /** The projects of everyone in the form: user id => projects. Throws when something is missing. */
    private function checkedTods(): array
    {
        $checked = $errors = [];
        foreach ($this->todPicked() as $userId) {
            // The form of one person has its message under the form, the team's under each person
            $key = $this->todForTeam ? "todPerson.$userId" : 'todProjects';
            [$checked[$userId], $wrong, $error] = $this->checkedTodProjects($userId);

            if ($this->todForTeam && ! isset($this->todChoices[$userId])) $error = 'This person does not work under you in this team anymore. Take them out of the list.';
            $mark = self::todMark($this->todOf($userId));
            foreach ($this->todPeople as $i => $person) {
                if ($error || $wrong || $person['id'] !== $userId || $person['seen'] === $mark) continue;
                $this->todPeople[$i]['seen'] = $mark;
                $error = 'Someone else just added or changed this TOD. Save again to replace it with this one, or cancel to see it.';
            }
            $errors += $wrong + array_filter([$key => $error]);
        }
        if (! $checked) $errors['todProjects'] = 'Choose the people first.';
        if ($errors) throw ValidationException::withMessages($errors);

        return $checked;
    }

    /** Only the fields of the chosen kind, tidied. @return array{array, array<string, string>, ?string} projects, wrong fields, what is wrong with the day */
    private function checkedTodProjects(int $userId): array
    {
        $checked = $errors = [];
        $total   = 0;
        foreach (array_slice($this->todProjectsOf($userId), 0, Tod::MAX_PROJECTS, true) as $i => $typed) {
            $kind    = isset(Tod::KINDS[$typed['kind'] ?? '']) ? $typed['kind'] : 'online';
            $project = ['kind' => $kind];

            foreach (Tod::FIELDS as $field => [$label]) {
                if (! Tod::asks($kind, $field)) continue;
                $text = is_scalar($typed[$field] ?? '') ? trim((string) ($typed[$field] ?? '')) : '';
                $max  = Tod::isLong($field) ? 1000 : 100;

                if (str_ends_with($field, '_hours')) {
                    $text  = str_replace(',', '.', $text);
                    $error = $text !== '' && (! preg_match('/^\d{1,2}(\.\d{1,2})?$/', $text) || (float) $text > 24) ? 'Write a number from 0 to 24, such as 4 or 4.5.' : null;
                    $text  = $text === '' ? null : (float) $text;
                    $total += (float) $text;
                } else {
                    // In "both", the offline work is often on the same project
                    if ($text === '' && $field === 'offline_project' && $kind === 'both') $text = $project['project'];
                    $error = match (true) {
                        $text === '' && Tod::isExtra($kind, $field) => null,
                        $text === ''             => 'Write the ' . ($field === 'upwork' ? $label : lcfirst($label)) . '.',
                        mb_strlen($text) > $max  => "Keep it under $max characters.",
                        default                  => null,
                    };
                }

                if ($error) $errors["todProjects.$i.$field"] = $error;
                $project[$field] = $text === '' ? null : $text;
            }
            $checked[] = $project;
        }
        $missing = round(Tod::DAY_HOURS - $total, 2);
        $error   = match (true) {
            ! $checked   => 'Add a project.',
            $missing > 0 => 'A day needs ' . Tod::DAY_HOURS . " hours in total. Add $missing more, online or offline.",
            default      => null,
        };

        return [$checked, $errors, $error];
    }

    public function leadsTodTeam(): bool
    {
        return isset($this->todLeads[auth()->id()]);
    }

    private function todTeam(): ?Conversation
    {
        $team = $this->selectedConversation;

        return $team?->is_team && $this->isParticipant($team->id) ? $team : null;
    }
}
