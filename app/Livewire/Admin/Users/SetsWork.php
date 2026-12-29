<?php

namespace App\Livewire\Admin\Users;

use App\Models\User;

/** "Job title" and "Department" in the add and edit user forms. */
trait SetsWork
{
    public string $job_title  = '';
    public string $department = '';

    protected function workRules(): array
    {
        return ['job_title' => ['nullable', 'string', 'max:60'], 'department' => ['nullable', 'string', 'max:60']];
    }

    protected function workValues(): array
    {
        return User::tidyWork($this->job_title, $this->department, User::departments());
    }
}
