<?php

namespace App\Services;

/**
 * Formatting of a chat message. The text itself stays plain in "body", so search,
 * previews and notifications need to know nothing about it. Next to it is kept:
 *
 *   m: [[start, end, type, value?], …]   parts of the text, counted in characters
 *      b, i, u, s = bold, italic, underline, strikethrough, k = code
 *      c = text colour, h = highlight, z = size, a = link
 *   l: {line number: "ul" | "ol" | "quote" | "code"}
 *
 * The browser sends this as JSON (resources/js/rich-text.js). Only what is listed
 * here is let through, and the HTML is always made here: people never send HTML.
 */
class RichText
{
    public const COLOURS    = ['red', 'orange', 'yellow', 'green', 'teal', 'blue', 'purple', 'pink', 'gray'];
    public const HIGHLIGHTS = ['yellow', 'green', 'blue', 'pink', 'orange', 'purple', 'gray'];

    private const MAX_MARKS = 1000;
    private const MAX_JSON  = 100_000;
    private const LINES     = ['ul', 'ol', 'quote', 'code'];

    /** Only what is allowed and lies inside the text; null when nothing is left. */
    public static function clean(?string $json, string $text): ?array
    {
        if ($json === null || $json === '' || strlen($json) > self::MAX_JSON) return null;
        $given = json_decode($json, true);
        if (! is_array($given)) return null;

        $length = mb_strlen($text);
        $marks  = [];
        foreach (is_array($given['m'] ?? null) ? array_slice($given['m'], 0, self::MAX_MARKS) : [] as $mark) {
            if (! is_array($mark) || ! is_int($mark[0] ?? null) || ! is_int($mark[1] ?? null)) continue;
            [$start, $end] = [max(0, $mark[0]), min($length, $mark[1])];
            $type  = $mark[2] ?? null;
            $value = $mark[3] ?? null;
            $ok    = match ($type) {
                'b', 'i', 'u', 's', 'k' => true,
                'c' => in_array($value, self::COLOURS, true),
                'h' => in_array($value, self::HIGHLIGHTS, true),
                'z' => in_array($value, ['sm', 'lg'], true),
                'a' => is_string($value) && strlen($value) <= 2000 && preg_match('/^https?:\/\/[^\s<>"\'\\\\]+$/iD', $value) === 1,
                default => false,
            };
            if ($ok && $start < $end) $marks[] = in_array($type, ['c', 'h', 'z', 'a'], true) ? [$start, $end, $type, $value] : [$start, $end, $type];
        }

        $lines = [];
        $count = substr_count($text, "\n") + 1;
        foreach (is_array($given['l'] ?? null) ? $given['l'] : [] as $line => $type) {
            if (is_int($line) && $line >= 0 && $line < $count && in_array($type, self::LINES, true)) $lines[$line] = $type;
        }
        ksort($lines);

        return array_filter(['m' => $marks, 'l' => $lines]) ?: null;
    }

    /**
     * The text without spaces around it, and the formatting moved along with it.
     *
     * @return array{0: string, 1: ?array}
     */
    public static function trimmed(string $text, ?string $json): array
    {
        $format = self::clean($json, $text);
        $body   = trim($text);
        if (! $format) return [$body, null];

        $cut     = substr($text, 0, strlen($text) - strlen(ltrim($text)));
        $shift   = mb_strlen($cut);
        $shifted = [
            'm' => array_map(fn ($mark) => [$mark[0] - $shift, $mark[1] - $shift] + $mark, $format['m'] ?? []),
            'l' => array_combine(array_map(fn ($line) => $line - substr_count($cut, "\n"), array_keys($format['l'] ?? [])), $format['l'] ?? []),
        ];

        return [$body, self::clean(json_encode($shifted), $body)];
    }

    /**
     * Safe HTML. $found are links and names the caller found in the text itself:
     * [start, end, "url", address] and [start, end, "at", CSS class].
     */
    public static function html(string $text, array $format, array $found = []): string
    {
        $kinds = $format['l'] ?? [];
        $html  = $open = '';
        $start = 0;
        $wrap  = ['ul' => 'ul', 'ol' => 'ol', 'quote' => 'blockquote', 'code' => 'pre'];

        foreach (explode("\n", $text) as $number => $line) {
            $kind = $kinds[$number] ?? '';
            $list = $kind === 'ul' || $kind === 'ol';
            if ($kind !== $open) {
                if ($open !== '') $html .= '</' . $wrap[$open] . '>';
                // A block starts on its own line already
                elseif ($number > 0 && $kind === '') $html .= "\n";
                if ($kind !== '') $html .= '<' . $wrap[$kind] . ' class="rt-' . $kind . '">';
            } elseif ($number > 0 && ! $list) {
                $html .= "\n";
            }

            $marks  = $kind === 'code' ? array_filter($found, fn ($mark) => $mark[2] === 'at') : array_merge($format['m'] ?? [], $found);
            $inside = self::lineHtml(mb_str_split($line), $start, $marks);
            $html  .= $list ? '<li>' . $inside . '</li>' : $inside;
            $open   = $kind;
            $start += mb_strlen($line) + 1;
        }

        return $open === '' ? $html : $html . '</' . $wrap[$open] . '>';
    }

    /** One line: cut where any mark starts or ends, then dress each piece. */
    private static function lineHtml(array $letters, int $from, array $marks): string
    {
        $to    = $from + count($letters);
        $marks = array_filter($marks, fn ($mark) => $mark[0] < $to && $mark[1] > $from);
        $cuts  = [$from, $to];
        foreach ($marks as $mark) array_push($cuts, max($from, $mark[0]), min($to, $mark[1]));
        $cuts = array_values(array_unique($cuts));
        sort($cuts);

        $html = '';
        for ($i = 0; $i + 1 < count($cuts); $i++) {
            $has = [];
            foreach ($marks as $mark) {
                if ($mark[0] <= $cuts[$i] && $mark[1] >= $cuts[$i + 1]) $has[$mark[2]] = $mark[3] ?? true;
            }
            $piece = e(implode('', array_slice($letters, $cuts[$i] - $from, $cuts[$i + 1] - $cuts[$i])));
            foreach (['k' => 'code', 's' => 's', 'u' => 'u', 'i' => 'em', 'b' => 'strong'] as $type => $tag) {
                if (isset($has[$type])) $piece = $type === 'k' ? "<code class=\"rt-k\">{$piece}</code>" : "<{$tag}>{$piece}</{$tag}>";
            }
            // The colour inside the highlight: there it takes the shade that is readable on it
            foreach (['z', 'c', 'h'] as $type) {
                if (isset($has[$type])) $piece = "<span class=\"rt-{$type} rt-{$type}-{$has[$type]}\">{$piece}</span>";
            }
            $url = $has['a'] ?? $has['url'] ?? null;
            if ($url !== null) {
                $url   = e($url);
                $piece = '<a class="msg-link" href="' . $url . '" data-href="' . $url . '" title="' . $url . '" onclick="window._openLinkMenu(event, this)">' . $piece . '</a>';
            } elseif (isset($has['at'])) {
                $piece = '<span class="' . $has['at'] . '">' . $piece . '</span>';
            }
            $html .= $piece;
        }

        return $html;
    }

    /** For a text file or the clipboard: "• " and "1. " before list items, and the address after a link. */
    public static function plain(string $text, ?array $format): string
    {
        if (! $format) return $text;

        $links   = array_filter($format['m'] ?? [], fn ($mark) => $mark[2] === 'a');
        $letters = mb_str_split($text);
        foreach ($links as [, $end, , $url]) $letters[$end - 1] .= " ({$url})";
        // Put together from the letters, so that an address never moves a line
        $lines  = explode("\n", implode('', $letters));
        $number = 0;
        foreach ($lines as $i => $line) {
            $kind   = $format['l'][$i] ?? '';
            $number = $kind === 'ol' ? $number + 1 : 0;
            $lines[$i] = match ($kind) { 'ul' => '• ', 'ol' => $number . '. ', 'quote' => '> ', default => '' } . $line;
        }

        return implode("\n", $lines);
    }
}
