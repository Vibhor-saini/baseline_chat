<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The shared notes page of a group, as it was after one save. The newest row
 * of a group is the page; the older ones are its history.
 */
class GroupNote extends Model
{
    public const UPDATED_AT = null;
    public const MAX_LENGTH = 10000;
    /** How many saves the history shows. One more is kept, to show what the oldest of them changed. */
    public const HISTORY = 50;

    protected $fillable = ['conversation_id', 'saved_by', 'body'];

    protected $casts = ['saved_by' => 'integer'];

    public function author() { return $this->belongsTo(User::class, 'saved_by'); }

    public static function latestIn(int $conversationId): ?self
    {
        return static::where('conversation_id', $conversationId)->with('author:id,name')->latest('id')->first();
    }

    public function by(): string
    {
        return $this->saved_by === auth()->id() ? 'you' : ($this->author?->name ?? 'someone who left');
    }

    /** The save before this one. */
    public function previous(): ?self
    {
        return static::where('conversation_id', $this->conversation_id)->where('id', '<', $this->id)->latest('id')->first();
    }

    /** Safe HTML: links, "# Heading" and "- point" lines, everything else as written. */
    public function html(): string
    {
        $html = '';
        foreach (explode("\n", Message::linksHtml($this->body)) as $line) {
            $html .= match (true) {
                preg_match('/^#{1,3} +(.+)/u', $line, $m) === 1    => "<h3>$m[1]</h3>",
                preg_match('/^\s*[-*•] +(.+)/u', $line, $m) === 1  => "<p class=\"note-point\">$m[1]</p>",
                trim($line) === ''                                 => '<p class="note-gap"></p>',
                default                                            => "<p>$line</p>",
            };
        }

        return $html;
    }

    /** The lines that differ between two texts, in order: [['+' or '-', line], …]. */
    public static function changes(string $old, string $new): array
    {
        $a = $old === '' ? [] : explode("\n", $old);
        $b = $new === '' ? [] : explode("\n", $new);
        while ($a && $b && $a[0] === $b[0])       { array_shift($a); array_shift($b); }
        while ($a && $b && end($a) === end($b))   { array_pop($a); array_pop($b); }

        $rows = fn (string $sign, array $lines) => array_map(fn ($line) => [$sign, $line], $lines);
        [$n, $m] = [count($a), count($b)];
        if (! $n || ! $m || $n * $m > 200000) return [...$rows('-', $a), ...$rows('+', $b)];

        // Longest list of lines both have
        $same = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $same[$i][$j] = $a[$i] === $b[$j] ? $same[$i + 1][$j + 1] + 1 : max($same[$i + 1][$j], $same[$i][$j + 1]);
            }
        }

        $out = [];
        for ($i = $j = 0; $i < $n || $j < $m;) {
            if ($i < $n && $j < $m && $a[$i] === $b[$j]) { $i++; $j++; }
            elseif ($j >= $m || ($i < $n && $same[$i + 1][$j] >= $same[$i][$j + 1])) $out[] = ['-', $a[$i++]];
            else $out[] = ['+', $b[$j++]];
        }

        return $out;
    }
}
