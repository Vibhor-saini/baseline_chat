<?php

namespace App\Livewire\Admin;

use App\Models\Conversation;
use App\Models\User;
use App\Services\Teams as TeamService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** "Manage teams": admins make teams and choose who is in them. */
class Teams extends Component
{
    public string $search = '';

    /** The open box: '' = none, 'form' (new or edit) or 'people'. */
    #[Locked]
    public string $box = '';

    /** The team the box is about; null = a new one. */
    #[Locked]
    public ?int $teamId = null;

    public string $name         = '';
    public string $description  = '';
    public string $peopleSearch = '';
    public array  $people       = [];

    /** The TL: of a new team, or of the people who are being added. Empty = none. */
    public string $tl = '';

    /** Livewire requests don't go through the page's "admin" check by themselves. */
    public function hydrate(): void
    {
        abort_unless((bool) auth()->user()?->is_admin, 403);
    }

    public function openForm(?int $teamId = null): void
    {
        $this->close();
        if ($teamId) {
            $team = Conversation::teams()->findOrFail($teamId);
            $this->teamId      = $team->id;
            $this->name        = (string) $team->name;
            $this->description = (string) $team->description;
        } else {
            $this->people = [(string) auth()->id()];
        }
        $this->box = 'form';
    }

    public function openPeople(int $teamId): void
    {
        $this->close();
        $this->teamId = Conversation::teams()->findOrFail($teamId)->id;
        $this->box    = 'people';
        $this->suggestTl();
    }

    /** With one TL in the team, new people most likely work under them. */
    private function suggestTl(): void
    {
        $leads    = Conversation::teams()->find($this->teamId)?->members()->where('is_tl', true)->pluck('users.id');
        $this->tl = $leads?->count() === 1 ? (string) $leads[0] : '';
    }

    public function close(): void
    {
        $this->reset('box', 'teamId', 'name', 'description', 'people', 'peopleSearch', 'tl');
        $this->resetValidation();
    }

    public function save(): void
    {
        $this->name        = trim(preg_replace('/\s+/u', ' ', $this->name) ?? '');
        $this->description = trim(str_replace("\r\n", "\n", $this->description));
        $this->validate(['name' => 'required|string|max:60', 'description' => 'nullable|string|max:500'], [
            'name.required'   => 'Give the team a name.',
            'name.max'        => 'Keep the name under 60 characters.',
            'description.max' => 'Keep the description under 500 characters.',
        ]);
        if (TeamService::nameTaken($this->name, $this->teamId)) {
            throw ValidationException::withMessages(['name' => 'There is already a team with this name.']);
        }

        if ($this->teamId) {
            TeamService::rename(Conversation::teams()->findOrFail($this->teamId), $this->name, $this->description ?: null);
            session()->flash('success', 'Team saved.');
        } else {
            TeamService::create($this->name, $this->description ?: null, $this->pickedIds(), (int) $this->tl ?: null);
            session()->flash('success', "{$this->name} is ready.");
        }
        $this->close();
    }

    public function addPeople(): void
    {
        $this->resetValidation();
        if (! $ids = $this->pickedIds()) {
            throw ValidationException::withMessages(['people' => 'Choose at least one person.']);
        }
        TeamService::add(Conversation::teams()->findOrFail($this->teamId), $ids, leadId: (int) $this->tl ?: null);
        $this->reset('people', 'peopleSearch');
    }

    public function removePerson(int $userId): void
    {
        TeamService::remove(Conversation::teams()->findOrFail($this->teamId), User::findOrFail($userId));
    }

    public function setAdmin(int $userId, bool $admin): void
    {
        TeamService::setAdmin(Conversation::teams()->findOrFail($this->teamId), User::findOrFail($userId), $admin);
    }

    public function setLead(int $userId, bool $lead): void
    {
        TeamService::setLead(Conversation::teams()->findOrFail($this->teamId), User::findOrFail($userId), $lead);
        $this->suggestTl();
    }

    /** @param string $leadId the id of a TL in this team, or empty for nobody */
    public function setUnder(int $userId, string $leadId): void
    {
        TeamService::setUnder(Conversation::teams()->findOrFail($this->teamId), User::findOrFail($userId), (int) $leadId ?: null);
    }

    public function delete(int $teamId): void
    {
        $team = Conversation::teams()->findOrFail($teamId);
        TeamService::delete($team);
        session()->flash('success', "{$team->name} was deleted.");
    }

    private function pickedIds(): array
    {
        return array_map('intval', array_filter($this->people, 'is_numeric'));
    }

    public function render()
    {
        $teams = Conversation::teams()
            ->when(trim($this->search) !== '', fn ($q) => $q->where('name', 'like', '%' . trim($this->search) . '%'))
            ->with(['members' => fn ($q) => $q->select('users.id', 'users.name', 'users.profile_image', 'users.is_tl', 'users.tl_level')->orderBy('users.name')])
            ->orderBy('name')->get();

        $team    = $this->box === 'people' ? Conversation::teams()->find($this->teamId) : null;
        $members = $team ? $team->members()->orderByRaw("case when group_members.role = 'admin' then 0 else 1 end")->orderBy('users.name')->get() : collect();

        // Who can be ticked: everybody who can sign in and is not in the team yet
        $choices = ($this->box === 'people' && $team) || ($this->box === 'form' && ! $this->teamId)
            ? User::where('account_status', 'active')->whereNotIn('id', $members->pluck('id'))
                ->orderBy('name')->get(['id', 'name', 'email', 'profile_image', 'job_title', 'department'])
            : collect();
        $term = trim($this->peopleSearch);

        return view('livewire.admin.teams', [
            'teams'   => $teams,
            'team'    => $team,
            'members' => $members,
            'tls'     => $this->box === 'form' ? $choices->whereIn('id', $this->pickedIds()) : $members->where('is_tl', true),
            'anyone'  => $choices->isNotEmpty(),
            'choices' => $term === '' ? $choices : $choices->filter(fn ($u) => mb_stripos("{$u->name} {$u->email} {$u->work()}", $term) !== false),
        ]);
    }
}
