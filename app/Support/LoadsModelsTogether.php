<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Livewire\Features\SupportModels\SupportModels;

use function Livewire\on;

/**
 * On every click Livewire loads the chats and messages on the page again, one
 * query for each. This loads all of a kind with one query first; Livewire then
 * finds them ready. Any that are missing it still looks up itself.
 */
class LoadsModelsTogether
{
    public static function boot(): void
    {
        on('snapshot-verified', fn (array $snapshot) => self::load($snapshot['data'] ?? []));
    }

    private static function load(array $data): void
    {
        $keys = [];
        array_walk($data, function ($value) use (&$keys) { self::collect($value, $keys); });

        foreach ($keys as $class => $ids) {
            if (count($ids) < 2 || ! is_a($class, Model::class, true)) continue;

            foreach (array_chunk(array_keys($ids), 500) as $some) {
                (new $class)->newQueryForRestoration($some)->get()
                    ->each(fn ($model) => SupportModels::rememberResolvedModel($model));
            }
        }
    }

    /** A model is kept as [null, ['class' => …, 'key' => …, 's' => 'mdl']]. */
    private static function collect(mixed $value, array &$keys): void
    {
        if (! is_array($value)) return;

        if (($value[1]['s'] ?? null) === 'mdl') {
            if (isset($value[1]['key'], $value[1]['class']) && is_scalar($value[1]['key'])) $keys[$value[1]['class']][$value[1]['key']] = true;
            return;
        }
        foreach ($value as $inner) self::collect($inner, $keys);
    }
}
