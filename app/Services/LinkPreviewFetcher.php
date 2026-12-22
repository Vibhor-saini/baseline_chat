<?php

namespace App\Services;

use App\Models\LinkPreview;
use App\Models\Message;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Reads the title, description and picture of the first link in a message.
 *
 * The server opens a page that a user typed, so it only ever talks to public
 * internet addresses: every host (and every redirect) is resolved first and
 * refused if it points at this machine or a private network, and the request
 * is pinned to the address that was checked. Pages are read with short time
 * limits and at most MAX_BYTES (stopping at </head>), and nothing from them is run or followed
 * except the page's own redirects.
 */
class LinkPreviewFetcher
{
    public const MAX_BYTES = 2 * 1024 * 1024;   // big sites put their head far down
    private const MAX_REDIRECTS = 3;
    private const URL_PATTERN = '/https?:\/\/[^\s<>"\']+/i';   // same as the message view

    /** Tests replace DNS with this: fn (string $host): string[] of IP addresses. */
    public static ?\Closure $resolver = null;

    /** The first web link in a text, without punctuation that ends the sentence. */
    public static function firstUrl(?string $text): ?string
    {
        if (! $text || ! preg_match(self::URL_PATTERN, $text, $m)) return null;

        $url = $m[0];
        while ($url !== '') {
            $last = substr($url, -1);
            $unbalancedParen = $last === ')' && substr_count($url, ')') > substr_count($url, '(');
            if (! str_contains('.,;:!?\'"', $last) && ! $unbalancedParen) break;
            $url = substr($url, 0, -1);
        }

        return strlen($url) > 10 && strlen($url) <= 2000 ? $url : null;
    }

    /** Fetch (or reuse) the preview for a message's first link and attach it; clears it if the link is gone. */
    public function attachTo(Message $message): ?LinkPreview
    {
        $url = $message->type === 'text' && ! $message->trashed()
            ? self::firstUrl($message->body)
            : null;

        $preview = $url ? $this->previewFor($url) : null;

        if ($message->link_preview_id !== $preview?->id) {
            $message->forceFill(['link_preview_id' => $preview?->id])->saveQuietly();
        }

        return $preview;
    }

    /** One row per link; a page is read again after a week (a failed one after an hour). */
    public function previewFor(string $url): LinkPreview
    {
        $hash     = hash('sha256', $url);
        $existing = LinkPreview::where('url_hash', $hash)->first();

        if ($existing && $existing->fetched_at
            && $existing->fetched_at->gt($existing->failed ? now()->subHour() : now()->subDays(7))) {
            return $existing;
        }

        $data = $this->fetch($url) ?? [
            'failed' => true, 'title' => null, 'description' => null, 'image_url' => null, 'site_name' => null,
        ];

        return LinkPreview::updateOrCreate(
            ['url_hash' => $hash],
            array_merge(['url' => $url, 'fetched_at' => now(), 'failed' => false], $data)
        );
    }

    /** Title, description, picture and site name of a page, or null if it cannot be read safely. */
    public function fetch(string $url): ?array
    {
        // YouTube pages carry no title tags for ordinary visitors; its oEmbed API has them
        if ($this->isYouTube($url)) {
            return $this->fetchYouTube($url);
        }

        [$response, $finalUrl] = $this->safeGet($url, 'text/html,application/xhtml+xml');
        if (! $response) return null;
        if (! str_contains(strtolower($response->header('Content-Type')), 'html')) return null;

        return $this->parse($this->readLimited($response), $finalUrl);
    }

    /**
     * GET a URL, following up to MAX_REDIRECTS redirects, each one checked again.
     * @return array{0: ?\Illuminate\Http\Client\Response, 1: string}
     */
    private function safeGet(string $url, string $accept): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->safeTarget($url);
            if (! $target) return [null, $url];

            try {
                $response = Http::withOptions([
                        'allow_redirects' => false,
                        'stream'          => true,
                        // Connect to the address that was checked, not a fresh DNS answer
                        'curl'            => [CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . $target['ip']]],
                    ])
                    ->withHeaders([
                        'User-Agent'      => 'Mozilla/5.0 (compatible; BaselineChat-LinkPreview/1.0)',
                        'Accept'          => $accept,
                        'Accept-Language' => 'en-US,en;q=0.8',
                    ])
                    ->connectTimeout(3)
                    ->timeout(6)
                    ->get($url);
            } catch (\Throwable) {
                return [null, $url];
            }

            if ($response->redirect()) {
                $location = $response->header('Location');
                $url = $location === '' ? null : $this->absoluteUrl($location, $url);
                if (! $url) return [null, ''];
                continue;
            }

            return [$response->successful() ? $response : null, $url];
        }

        return [null, $url];   // too many redirects
    }

    private function isYouTube(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be'], true);
    }

    /** Video title, channel and thumbnail from YouTube's public oEmbed endpoint. */
    private function fetchYouTube(string $url): ?array
    {
        [$response] = $this->safeGet(
            'https://www.youtube.com/oembed?format=json&url=' . rawurlencode($url),
            'application/json'
        );
        if (! $response) return null;

        $data = json_decode($this->readLimited($response, false), true);
        $title = is_array($data) ? trim((string) ($data['title'] ?? '')) : '';
        if ($title === '') return null;

        $thumb = (string) ($data['thumbnail_url'] ?? '');

        return [
            'title'       => Str::limit($title, 200, '…'),
            'description' => ! empty($data['author_name']) ? Str::limit((string) $data['author_name'], 300, '…') : null,
            'image_url'   => str_starts_with($thumb, 'https://') && strlen($thumb) <= 2000 ? $thumb : null,
            'site_name'   => 'YouTube',
        ];
    }

    /** Pull the preview fields out of a page's HTML. Public so tests can check it alone. */
    public function parse(string $html, string $pageUrl): ?array
    {
        if (trim($html) === '') return null;

        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $meta = [];
        foreach ($doc->getElementsByTagName('meta') as $tag) {
            $key = strtolower(trim($tag->getAttribute('property') ?: $tag->getAttribute('name')));
            if ($key !== '' && ! isset($meta[$key])) {
                $meta[$key] = $tag->getAttribute('content');
            }
        }
        $titleTag = $doc->getElementsByTagName('title')->item(0)?->textContent ?? '';

        // Collapse spaces and drop invisible marks (e.g. a left-to-right mark) at the ends
        $clean = fn (string $v): string => preg_replace('/^[\p{Cf}\s]+|[\p{Cf}\s]+$/u', '', preg_replace('/\s+/u', ' ', $v)) ?? '';

        $pick = function (array $keys) use ($meta, $clean): string {
            foreach ($keys as $k) {
                $v = $clean((string) ($meta[$k] ?? ''));
                if ($v !== '') return $v;
            }
            return '';
        };

        $title = $pick(['og:title', 'twitter:title']) ?: $clean($titleTag);
        if ($title === '') return null;

        $image = $pick(['og:image:secure_url', 'og:image', 'twitter:image', 'twitter:image:src']);
        $image = $image !== '' ? $this->absoluteUrl($image, $pageUrl) : null;
        // Only pictures over https, so the chat page never loads insecure content
        if ($image && (! str_starts_with($image, 'https://') || strlen($image) > 2000)) $image = null;

        $host = preg_replace('/^www\./i', '', (string) parse_url($pageUrl, PHP_URL_HOST));

        return [
            'title'       => Str::limit($title, 200, '…'),
            'description' => Str::limit($pick(['og:description', 'twitter:description', 'description']), 300, '…') ?: null,
            'image_url'   => $image,
            'site_name'   => Str::limit($pick(['og:site_name']) ?: $host, 100, '…'),
        ];
    }

    /** Host, port and checked IP for a URL, or null if it must not be opened. */
    private function safeTarget(string $url): ?array
    {
        $parts = parse_url($url);
        if (! $parts || empty($parts['host'])) return null;

        $scheme = strtolower($parts['scheme'] ?? '');
        if (! in_array($scheme, ['http', 'https'], true)) return null;
        if (isset($parts['user']) || isset($parts['pass'])) return null;

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (! in_array($port, [80, 443], true)) return null;   // only normal web ports

        $host = strtolower(trim($parts['host'], '[]'));
        $ips  = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolve($host);
        if (! $ips) return null;

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) return null;   // any private answer → refuse the whole host
        }

        $ipv4 = array_values(array_filter($ips, fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)));
        $ip   = $ipv4[0] ?? '[' . $ips[0] . ']';

        return ['host' => $host, 'port' => $port, 'ip' => $ip];
    }

    /** @return string[] */
    private function resolve(string $host): array
    {
        if (self::$resolver) return (self::$resolver)($host);

        $ips = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            foreach (@dns_get_record($host, $type) ?: [] as $record) {
                if (! empty($record[$field])) $ips[] = $record[$field];
            }
        }
        if (! $ips) {
            $ips = @gethostbynamel($host) ?: [];
        }

        return array_values(array_unique($ips));
    }

    /** True only for addresses on the public internet. */
    public static function isPublicIp(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) return false;

        // IPv6 that carries an IPv4 address (::ffff:127.0.0.1, ::127.0.0.1, 64:ff9b::7f00:1)
        if (str_contains($ip, ':')) {
            $packed = inet_pton($ip);
            $prefix12 = substr($packed, 0, 12);
            if ($prefix12 === str_repeat("\0", 10) . "\xff\xff" || $prefix12 === str_repeat("\0", 12)
                || substr($packed, 0, 4) === "\x00\x64\xff\x9b") {
                return self::isPublicIp(inet_ntop(substr($packed, 12)));
            }
        }

        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        // Ranges PHP's flags do not cover
        $blocked = [
            '0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '198.18.0.0/15',
            '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
            '::/128', '::1/128', 'fc00::/7', 'fe80::/10', 'ff00::/8', '2001:db8::/32',
        ];
        foreach ($blocked as $cidr) {
            if (self::inCidr($ip, $cidr)) return false;
        }

        return true;
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $ipBin  = inet_pton($ip);
        $netBin = inet_pton($net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) return false;

        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) return false;
        if ($bits % 8 === 0) return true;

        $mask = chr((0xff << (8 - $bits % 8)) & 0xff);
        return ($ipBin[$bytes] & $mask) === ($netBin[$bytes] & $mask);
    }

    /**
     * Read the body, at most MAX_BYTES. For a page, stop once </head> has arrived:
     * the preview tags live in the head, and big sites put it far down.
     */
    private function readLimited($response, bool $stopAtHead = true): string
    {
        $body = $response->toPsrResponse()->getBody();
        $html = '';
        while (! $body->eof() && strlen($html) < self::MAX_BYTES) {
            $chunk = $body->read(16384);
            if ($chunk === '') break;
            $html .= $chunk;
            // look only at the newest part (plus a little overlap) for </head>
            if ($stopAtHead && stripos(substr($html, -(strlen($chunk) + 8)), '</head>') !== false) break;
        }
        $body->close();

        return substr($html, 0, self::MAX_BYTES);
    }

    /** Turn a link found on a page (or a redirect) into a full http(s) URL. */
    private function absoluteUrl(string $link, string $base): ?string
    {
        $link = trim($link);
        if ($link === '') return null;

        if (preg_match('#^https?://#i', $link)) return $link;

        $b = parse_url($base);
        if (! $b || empty($b['host'])) return null;
        $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');

        if (str_starts_with($link, '//')) return $b['scheme'] . ':' . $link;
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $link)) return null;   // javascript:, data:, mailto: …
        if (str_starts_with($link, '/')) return $origin . $link;

        $dir = isset($b['path']) ? preg_replace('#/[^/]*$#', '/', $b['path']) : '/';
        return $origin . ($dir ?: '/') . $link;
    }
}
