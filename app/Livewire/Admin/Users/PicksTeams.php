<?php

namespace App\Livewire\Admin\Users;

use App\Models\Conversation;
use Illuminate\Validation\Rule;

/** The "Teams" boxes in the add and edit user forms. */
trait PicksTeams
{
    /** Ids of the ticked teams. */
    public array $teams = [];

    protected function teamRules(): array
    {
        return [
            'teams'   => ['array'],
            'teams.*' => [Rule::exists('conversations', 'id')->where('is_team', true)->whereNull('deleted_at')],
        ];
    }

    protected function messages(): array
    {
        return ['teams.*.exists' => 'One of these teams was deleted. Please check the list again.'];
    }

    protected function allTeams()
    {
        return Conversation::teams()->withCount('members')->orderBy('name')->get();
    }
}
