<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * TOD, the tasks of the day: what one person works on that day, per project.
 * A project is billed online (Upwork), offline, or both.
 */
class Tod extends Model
{
    public const MAX_PROJECTS = 10;

    /** A day has at least this many hours, online and offline of all projects together. */
    public const DAY_HOURS = 8;

    public const KINDS = ['online' => 'Online', 'offline' => 'Offline', 'both' => 'Both'];

    /** Every field of a project: its label, and the kinds it is asked for. */
    public const FIELDS = [
        'client'          => ['Client name', ['online', 'both']],
        'project'         => ['Client project name', ['online', 'both']],
        'upwork'          => ['Upwork ID name', ['online', 'both']],
        'online_hours'    => ['Online hours', ['online', 'both']],
        'online_task'     => ['Online task', ['online', 'both']],
        'offline_project' => ['Offline project name', ['online', 'offline', 'both']],
        'offline_hours'   => ['Offline hours', ['online', 'offline', 'both']],
        'offline_task'    => ['Offline task', ['online', 'offline', 'both']],
    ];

    protected $fillable = ['conversation_id', 'user_id', 'day', 'projects'];

    protected $casts = ['user_id' => 'integer', 'day' => 'date:Y-m-d', 'projects' => 'array'];

    public function user() { return $this->belongsTo(User::class); }

    /** The working day: a shift that goes on after midnight still belongs to the day it began. */
    public static function today(): string
    {
        return now()->subHours(6)->toDateString();
    }

    public static function emptyProject(): array
    {
        return ['kind' => 'online'] + array_fill_keys(array_keys(self::FIELDS), '');
    }

    public static function asks(string $kind, string $field): bool
    {
        return in_array($kind, self::FIELDS[$field][1], true);
    }

    /** An online project can have some offline billing too, but doesn't have to. */
    public static function isExtra(string $kind, string $field): bool
    {
        return $kind === 'online' && str_starts_with($field, 'offline_');
    }

    /** The fields to show for a project, in parts: the online billing, then the offline billing. */
    public static function parts(callable $shown): array
    {
        $fields  = array_filter(array_keys(self::FIELDS), $shown);
        $offline = array_filter($fields, fn ($field) => str_starts_with($field, 'offline_'));

        return array_filter([array_diff($fields, $offline), $offline]);
    }

    /** @param string $which 'online' | 'offline' */
    public function hours(string $which): float
    {
        return (float) array_sum(array_map(fn ($p) => (float) ($p["{$which}_hours"] ?? 0), $this->projects));
    }
}
