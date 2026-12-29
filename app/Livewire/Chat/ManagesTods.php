<?php

namespace App\Livewire\Chat;

use App\Models\Conversation;
use App\Models\Tod;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/** The TOD tab of a team: everyone adds their tasks of the day, and the team sees them all. */
trait ManagesTods
{
    /** The team I'm filling in the form for, null when it is closed. */
    #[Locked] public ?int $todTeamId = null;
    #[Locked] public string $todFormDay = '';

    /** What is typed in the form, one item per project (see Tod::FIELDS). */
    public array $todProjects = [];

    /** The day on screen, empty for today. */
    #[Locked] public string $todDay = '';

    /** The same day in the date box, never empty. */
    public string $todDate = '';

    /** ['day' => 'Y-m-d', 'mine' => ?Tod, 'all' => [Tod, …], 'missing' => [names]] */
    #[Computed]
    public function tods(): array
    {
        $team = $this->todTeam();
        $day  = $this->todDay ?: Tod::today();
        if (! $team) return ['day' => $day, 'mine' => null, 'all' => [], 'missing' => []];

        $all = Tod::where('conversation_id', $team->id)->whereDate('day', $day)->with('user:id,name,profile_image')
            ->oldest('id')->get();
        // App admins look at the list, they don't have to be on it
        $missing = $day !== Tod::today() ? [] : User::canSignIn()->where('is_admin', false)
            ->whereKey(array_diff($team->recipientIds(0), $all->pluck('user_id')->all()))->orderBy('name')->pluck('name')->all();

        return ['day' => $day, 'mine' => $all->firstWhere('user_id', auth()->id()), 'all' => $all->all(), 'missing' => $missing];
    }

    public function showTodDay(string $day): void
    {
        $date  = rescue(fn () => Carbon::createFromFormat('!Y-m-d', $day), null, false);
        $today = Tod::today();
        $this->todDay = $date && $date->format('Y-m-d') === $day && $day < $today ? $day : '';
        unset($this->tods);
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

    /** My TOD of today, or a new one with the projects of my last one already in it. */
    public function openTodForm(): void
    {
        $team = $this->todTeam();
        if (! $team) return;

        $this->closeTodForm();
        $this->showTodDay('');
        $mine = $this->tods['mine'];
        $last = $mine ?? Tod::where(['conversation_id' => $team->id, 'user_id' => auth()->id()])->latest('day')->first();

        $this->todProjects = array_map(function ($project) use ($mine) {
            if (! $mine) $project = array_diff_key($project, array_flip(['online_task', 'online_hours', 'offline_task', 'offline_hours']));

            return array_map(fn ($value) => (string) $value, array_merge(Tod::emptyProject(), $project));
        }, $last?->projects ?: [Tod::emptyProject()]);
        $this->todTeamId  = $team->id;
        $this->todFormDay = Tod::today();
    }

    public function closeTodForm(): void
    {
        $this->reset('todTeamId', 'todProjects', 'todFormDay');
        $this->resetErrorBag();
    }

    public function addTodProject(): void
    {
        if ($this->todTeamId && count($this->todProjects) < Tod::MAX_PROJECTS) $this->todProjects[] = Tod::emptyProject();
    }

    public function removeTodProject(int $index): void
    {
        if (count($this->todProjects) < 2) return;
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
        $projects = $this->checkedTodProjects();
        $tod      = Tod::updateOrCreate(
            // The day the form was opened, also when it is saved after the day changed
            ['conversation_id' => $team->id, 'user_id' => auth()->id(), 'day' => $this->todFormDay],
            ['projects' => $projects],
        );

        $this->closeTodForm();
        unset($this->tods);
        if ($tod->wasRecentlyCreated) {
            $team->addSystemLine(auth()->user()->name . ' added the TOD', auth()->id());
            unset($this->groupActivity);
        }
        $this->refreshConversationData();
        $this->tellGroup($team);
    }

    /** Only the fields of the chosen kind, tidied. Throws when something is missing. */
    private function checkedTodProjects(): array
    {
        $checked = $errors = [];
        $total   = 0;
        foreach (array_slice(array_values($this->todProjects), 0, Tod::MAX_PROJECTS) as $i => $typed) {
            $kind    = isset(Tod::KINDS[$typed['kind'] ?? '']) ? $typed['kind'] : 'online';
            $project = ['kind' => $kind];

            foreach (Tod::FIELDS as $field => [$label]) {
                if (! Tod::asks($kind, $field)) continue;
                $text = is_scalar($typed[$field] ?? '') ? trim((string) ($typed[$field] ?? '')) : '';
                $max  = str_ends_with($field, '_task') ? 1000 : 100;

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
        $errors['todProjects'] = match (true) {
            ! $checked   => 'Add a project.',
            $missing > 0 => 'A day needs ' . Tod::DAY_HOURS . " hours in total. Add $missing more, online or offline.",
            default      => null,
        };
        $errors = array_filter($errors);
        if ($errors) throw ValidationException::withMessages($errors);

        return $checked;
    }

    private function todTeam(): ?Conversation
    {
        $team = $this->selectedConversation;

        return $team?->is_team && $this->isParticipant($team->id) ? $team : null;
    }
}
