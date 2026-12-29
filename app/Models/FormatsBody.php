<?php

namespace App\Models;

use App\Services\RichText;

/** Links and "@Ravi" in a text people wrote: chat messages and thread replies. */
trait FormatsBody
{
    /**
     * Matches "@Ravi" for any of these names, the longest first so that
     * "@Ravi Kumar" is not taken for "@Ravi". An "@" inside a word, as in an
     * email address, does not count.
     */
    private static function mentionPattern(array $names): string
    {
        usort($names, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $names = implode('|', array_map(fn ($name) => preg_quote($name, '/'), $names));

        return '/(?<![\p{L}\p{M}\p{N}_])@(' . $names . ')(?![\p{L}\p{M}\p{N}_])/iu';
    }

    private static function namesEveryone(?string $body): bool
    {
        return str_contains((string) $body, '@') && preg_match(self::mentionPattern(['everyone']), $body) === 1;
    }

    /** Ids of the people named with "@" in this message. $people is id => name. */
    public function mentionedIn(array $people): array
    {
        if (! $people || $this->forwarded_from_id || ! str_contains((string) $this->body, '@')) return [];
        if ($this->mentionsEveryone()) return array_keys($people);

        preg_match_all(self::mentionPattern($people), $this->body, $found);
        $found = array_map('mb_strtolower', $found[1]);

        return array_keys(array_filter($people, fn ($name) => in_array(mb_strtolower($name), $found, true)));
    }

    /** A group admin sent it with "@everyone". Thread replies never do. */
    private function mentionsEveryone(): bool
    {
        return (bool) ($this->attributes['mention_everyone'] ?? false);
    }

    /**
     * The text as safe HTML, with links, and "@Ravi" marked for the people in
     * $people (id => name). Links are matched inside the already-escaped text
     * (the pattern stops at < > " '), so a match is safe HTML as it is.
     */
    public function bodyHtml(array $people = [], ?int $viewerId = null): string
    {
        if ($format = $this->body_format) return RichText::html((string) $this->body, $format, $this->foundIn((string) $this->body, $people, $viewerId));

        $parts   = preg_split('/(https?:\/\/[^\s<>"\']+)/i', e($this->body), -1, PREG_SPLIT_DELIM_CAPTURE);
        $all     = $this->mentionsEveryone();
        if ($all) $people['everyone'] = 'everyone';
        $pattern = $people ? self::mentionPattern(array_map(fn ($name) => e($name), $people)) : null;
        $me      = isset($people[$viewerId]) ? mb_strtolower(e($people[$viewerId])) : null;

        $html = '';
        foreach ($parts as $i => $part) {
            if ($i % 2) {
                $html .= '<a class="msg-link" href="' . $part . '" data-href="' . $part . '" onclick="window._openLinkMenu(event, this)" aria-label="Link: ' . $part . '">' . $part . '</a>';
            } elseif ($pattern && str_contains($part, '@')) {
                $html .= preg_replace_callback($pattern, fn ($m) => '<span class="msg-mention' .
                    match (true) {
                        $all && mb_strtolower($m[1]) === 'everyone' => ' msg-mention--me msg-mention--everyone',
                        mb_strtolower($m[1]) === $me                => ' msg-mention--me',
                        default                                     => '',
                    } . '">' . $m[0] . '</span>', $part) ?? $part;
            } else {
                $html .= $part;
            }
        }

        return $html;
    }

    /** Links and "@Ravi" in a text with formatting, as RichText::html() takes them. */
    private function foundIn(string $text, array $people, ?int $viewerId): array
    {
        $found = [];
        $add   = function (string $pattern, callable $mark) use ($text, &$found) {
            preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($matches as $match) {
                $start   = mb_strlen(substr($text, 0, $match[0][1]));
                $found[] = [$start, $start + mb_strlen($match[0][0]), ...$mark($match)];
            }
        };

        $add('/https?:\/\/[^\s<>"\']+/i', fn ($match) => ['url', $match[0][0]]);
        $all = $this->mentionsEveryone();
        $me  = mb_strtolower($people[$viewerId] ?? '');
        if ($all) $people['everyone'] = 'everyone';
        if ($people) $add(self::mentionPattern($people), fn ($match) => ['at', 'msg-mention' . match (true) {
            $all && mb_strtolower($match[1][0]) === 'everyone' => ' msg-mention--me msg-mention--everyone',
            mb_strtolower($match[1][0]) === $me                => ' msg-mention--me',
            default                                            => '',
        }]);

        return $found;
    }

    /** The text for a file or the clipboard, with its list numbers and link addresses. */
    public function plainBody(): string
    {
        return RichText::plain((string) $this->body, $this->body_format);
    }

    /** Any text as safe HTML with links only: in a forwarded message, "@Ravi" calls nobody. */
    public static function linksHtml(?string $text, ?array $format = null): string
    {
        return (new static)->forceFill(['body' => $text] + ($format ? ['body_format' => $format] : []))->bodyHtml();
    }
}
