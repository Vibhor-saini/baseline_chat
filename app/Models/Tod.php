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
        'client'          => ['Client name', ['online', 'offline', 'both']],
        'project'         => ['Client project name', ['online', 'both']],
        'upwork'          => ['Upwork ID name', ['online', 'offline', 'both']],
        'online_hours'    => ['Online hours', ['online', 'both']],
        'online_task'     => ['Online task', ['online', 'both']],
        'offline_project' => ['Offline project name', ['online', 'offline', 'both']],
        'offline_hours'   => ['Offline hours', ['online', 'offline', 'both']],
        'offline_task'    => ['Offline task', ['online', 'offline', 'both']],
        'note'            => ['Note', ['online', 'offline', 'both']],
    ];

    protected $fillable = ['conversation_id', 'user_id', 'day', 'projects'];

    protected $casts = ['user_id' => 'integer', 'filled_by' => 'integer', 'day' => 'date:Y-m-d', 'projects' => 'array'];

    public function user() { return $this->belongsTo(User::class); }

    /** The working day: a shift that goes on after midnight still belongs to the day it began. */
    public static function today(): string
    {
        return now()->subHours(6)->toDateString();
    }

    /** Saturday and Sunday are off. Someone who works then can add a TOD, nobody has to. */
    public static function isDayOff(string $day): bool
    {
        return \Carbon\Carbon::parse($day)->isWeekend();
    }

    public static function emptyProject(): array
    {
        return ['kind' => 'online'] + array_fill_keys(array_keys(self::FIELDS), '');
    }

    public static function asks(string $kind, string $field): bool
    {
        return in_array($kind, self::FIELDS[$field][1], true);
    }

    /** A note is never needed, nor the client of offline work. An online project can have some offline billing too, but doesn't have to. */
    public static function isExtra(string $kind, string $field): bool
    {
        return $field === 'note' || $kind === 'online' && str_starts_with($field, 'offline_')
            || $kind === 'offline' && in_array($field, ['client', 'upwork'], true);
    }

    /** Has more than one line. */
    public static function isLong(string $field): bool
    {
        return $field === 'note' || str_ends_with($field, '_task');
    }

    /** How a project is really billed, for its status: an online one can have offline work too. */
    public static function statuses(array $project): array
    {
        $kind = $project['kind'] ?? 'online';
        if ($kind === 'both' || ($kind === 'online' && array_filter(array_intersect_key($project, array_flip(['offline_project', 'offline_hours', 'offline_task']))))) return ['online', 'offline'];

        return [$kind];
    }

    /** What the TOD shows of a project, the same lines for everyone: [[label, text or null], …] */
    public static function lines(array $project): array
    {
        $get   = fn (string $field) => $project[$field] ?? null;
        $ways  = self::statuses($project);
        $two   = count($ways) > 1;
        $lines = [['Client name', $get('client')], ['Project name', $get($ways[0] === 'online' ? 'project' : 'offline_project')], ['Upwork', $get('upwork')]];
        foreach ($ways as $way) {
            $label = ucfirst($way);
            if ($two && $way === 'offline' && $get('offline_project') && $get('offline_project') !== $get('project')) $lines[] = ['Offline project', $get('offline_project')];
            $lines[] = [$two ? "$label task" : 'Task', $get("{$way}_task")];
            $lines[] = ["$label hours", $get("{$way}_hours")];
        }
        if ($get('note')) $lines[] = ['Note', $get('note')];

        return $lines;
    }

    /** The fields to ask for a project, in parts with a line between them. */
    public static function parts(string $kind): array
    {
        if ($kind === 'offline') return [['client', 'offline_project', 'upwork', 'offline_hours', 'offline_task'], ['note']];

        return [['client', 'project', 'upwork', 'online_hours', 'online_task'], ['offline_project', 'offline_hours', 'offline_task'], ['note']];
    }

    /** @param string $which 'online' | 'offline' */
    public function hours(string $which): float
    {
        return (float) array_sum(array_map(fn ($p) => (float) ($p["{$which}_hours"] ?? 0), $this->projects));
    }
}
