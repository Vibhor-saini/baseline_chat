<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\LinkPreview;
use App\Models\Message;
use App\Models\User;
use App\Services\LinkPreviewFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class LinkPreviewTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private Conversation $chat;

    private const PAGE = '<html><head><title>Fallback title</title>'
        . '<meta property="og:title" content="Laravel 12 released">'
        . '<meta property="og:description" content="What is new in this version.">'
        . '<meta property="og:image" content="/images/cover.png">'
        . '<meta property="og:site_name" content="Laravel News">'
        . '</head><body>hi</body></html>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Fake DNS: example.com and friends are public, intranet.test is private
        LinkPreviewFetcher::$resolver = fn (string $host) => match ($host) {
            'intranet.test' => ['10.0.0.5'],
            'sneaky.test'   => ['93.184.216.34', '127.0.0.1'],
            'nowhere.test'  => [],
            default         => ['93.184.216.34'],
        };

        $this->me = User::create(['name' => 'Me', 'email' => 'me@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active'])->fresh();
        $asha = User::create(['name' => 'Asha', 'email' => 'asha@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active'])->fresh();
        $this->chat = Conversation::create(['user_one_id' => $this->me->id, 'user_two_id' => $asha->id,
            'status' => 'accepted', 'last_message_at' => now()]);
    }

    protected function tearDown(): void
    {
        LinkPreviewFetcher::$resolver = null;
        parent::tearDown();
    }

    private function html(string $body = self::PAGE)
    {
        return Http::response($body, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public function test_first_url_is_found_without_trailing_punctuation(): void
    {
        $this->assertSame('https://example.com/a', LinkPreviewFetcher::firstUrl('dekho https://example.com/a, aur batao.'));
        $this->assertSame('https://en.wikipedia.org/wiki/Foo_(bar)', LinkPreviewFetcher::firstUrl('(see https://en.wikipedia.org/wiki/Foo_(bar))'));
        $this->assertSame('https://example.com/x', LinkPreviewFetcher::firstUrl('https://example.com/x https://other.com'));
        $this->assertNull(LinkPreviewFetcher::firstUrl('no link here'));
        $this->assertNull(LinkPreviewFetcher::firstUrl('ftp://example.com/file'));
    }

    public function test_sending_a_link_asks_the_page_to_fetch_its_card(): void
    {
        Http::fake(['https://example.com/*' => $this->html()]);

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->set('body', 'Ye padho https://example.com/news/laravel-12')
            ->call('sendMessage')
            ->assertDispatched('link-preview-needed');

        $message = Message::latest('id')->first();
        $this->assertNull($message->link_preview_id);   // sending did not wait for the website
        Http::assertNothingSent();

        // The page then calls the card endpoint as its own request
        $this->actingAs($this->me)
            ->postJson(route('chat.link-preview', $message->id))
            ->assertOk()
            ->assertJson(['changed' => true, 'showable' => true]);

        $message->refresh();
        $this->assertNotNull($message->link_preview_id);
        $preview = $message->linkPreview;
        $this->assertSame('Laravel 12 released', $preview->title);
        $this->assertSame('What is new in this version.', $preview->description);
        $this->assertSame('https://example.com/images/cover.png', $preview->image_url);
        $this->assertSame('Laravel News', $preview->site_name);

        // The card shows in the chat once the message is redrawn
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->call('refreshLinkPreview', $message->id)
            ->assertSeeHtml('msg-link-card')
            ->assertSee('Laravel 12 released')
            ->assertSee('Laravel News');
    }

    public function test_plain_message_asks_for_no_card_and_strangers_cannot_use_the_endpoint(): void
    {
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->set('body', 'koi link nahi')
            ->call('sendMessage')
            ->assertNotDispatched('link-preview-needed');

        Http::fake(['*' => $this->html()]);
        $message = Message::create(['conversation_id' => $this->chat->id, 'sender_id' => $this->me->id,
            'body' => 'https://example.com/private', 'type' => 'text']);
        $stranger = User::create(['name' => 'Stranger', 'email' => 's@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active']);

        $this->actingAs($stranger)->postJson(route('chat.link-preview', $message->id))->assertNotFound();
        $this->assertNull($message->fresh()->link_preview_id);
        Http::assertNothingSent();
    }

    public function test_youtube_links_use_the_oembed_api(): void
    {
        Http::fake([
            'https://www.youtube.com/oembed*' => Http::response([
                'title' => 'Shiv Bhajan | Lyrical', 'author_name' => 'Shiv Raga',
                'thumbnail_url' => 'https://i.ytimg.com/vi/abc/hqdefault.jpg',
            ], 200, ['Content-Type' => 'application/json']),
        ]);

        $data = app(LinkPreviewFetcher::class)->fetch('https://youtu.be/abc?si=xyz');

        $this->assertSame('Shiv Bhajan | Lyrical', $data['title']);
        $this->assertSame('Shiv Raga', $data['description']);
        $this->assertSame('https://i.ytimg.com/vi/abc/hqdefault.jpg', $data['image_url']);
        $this->assertSame('YouTube', $data['site_name']);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://www.youtube.com/oembed')
            && str_contains($r->url(), rawurlencode('https://youtu.be/abc?si=xyz')));
    }

    public function test_tags_far_down_a_big_page_are_still_found(): void
    {
        $filler = '<script>' . str_repeat('x', 900 * 1024) . '</script>';
        Http::fake(['https://example.com/*' => $this->html(
            "<html><head>$filler<title>\u{200E}Google Gemini</title>"
            . '<meta property="og:title" content="&#8206;Google Gemini"></head><body></body></html>'
        )]);

        $data = app(LinkPreviewFetcher::class)->fetch('https://example.com/app');

        $this->assertSame('Google Gemini', $data['title']);   // invisible mark removed
    }

    public function test_link_with_ampersand_shows_once_and_cannot_inject_html(): void
    {
        Message::create(['conversation_id' => $this->chat->id, 'sender_id' => $this->me->id,
            'body' => 'https://gemini.google.com/app/1?hl=en-IN&pli=1', 'type' => 'text']);
        Message::create(['conversation_id' => $this->chat->id, 'sender_id' => $this->me->id,
            'body' => 'https://evil.example/"><img src=x onerror=alert(1)>', 'type' => 'text']);

        $html = Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)->html();

        $this->assertStringContainsString('href="https://gemini.google.com/app/1?hl=en-IN&amp;pli=1"', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
        $this->assertStringNotContainsString('<img src=x onerror', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    public function test_same_link_is_fetched_only_once(): void
    {
        Http::fake(['https://example.com/*' => $this->html()]);
        $fetcher = app(LinkPreviewFetcher::class);

        $a = $fetcher->previewFor('https://example.com/page');
        $b = $fetcher->previewFor('https://example.com/page');

        $this->assertSame($a->id, $b->id);
        Http::assertSentCount(1);
    }

    public function test_private_and_local_addresses_are_never_opened(): void
    {
        Http::fake(['*' => $this->html()]);
        $fetcher = app(LinkPreviewFetcher::class);

        foreach ([
            'http://127.0.0.1/secret',
            'http://[::1]/secret',
            'http://169.254.169.254/latest/meta-data',
            'http://192.168.1.10/',
            'http://10.0.0.1/',
            'http://[::ffff:127.0.0.1]/',
            'http://intranet.test/',
            'http://sneaky.test/',
            'http://nowhere.test/',
            'http://example.com:8080/',
            'http://user:pass@example.com/',
        ] as $url) {
            $this->assertNull($fetcher->fetch($url), "should refuse $url");
        }

        Http::assertNothingSent();
    }

    public function test_redirect_into_private_network_is_refused(): void
    {
        Http::fake([
            'https://example.com/go'    => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
            'https://example.com/hop'   => Http::response('', 301, ['Location' => '/final']),
            'https://example.com/final' => $this->html(),
        ]);
        $fetcher = app(LinkPreviewFetcher::class);

        $this->assertNull($fetcher->fetch('https://example.com/go'));
        $this->assertSame('Laravel 12 released', $fetcher->fetch('https://example.com/hop')['title']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '169.254'));
    }

    public function test_non_html_and_untitled_pages_give_no_card(): void
    {
        Http::fake([
            'https://example.com/file.zip' => Http::response('PK...', 200, ['Content-Type' => 'application/zip']),
            'https://example.com/blank'    => $this->html('<html><body>no title</body></html>'),
            'https://example.com/broken'   => Http::response('oops', 500, ['Content-Type' => 'text/html']),
        ]);
        $fetcher = app(LinkPreviewFetcher::class);

        foreach (['file.zip', 'blank', 'broken'] as $path) {
            $preview = $fetcher->previewFor("https://example.com/$path");
            $this->assertTrue($preview->failed, $path);
            $this->assertFalse($preview->isShowable(), $path);
        }
    }

    public function test_insecure_or_script_pictures_are_dropped_and_title_falls_back(): void
    {
        $fetcher = app(LinkPreviewFetcher::class);

        $data = $fetcher->parse('<title> Plain  title </title><meta property="og:image" content="http://cdn.example.com/a.png">', 'https://example.com/');
        $this->assertSame('Plain title', $data['title']);
        $this->assertNull($data['image_url']);
        $this->assertSame('example.com', $data['site_name']);

        $data = $fetcher->parse('<title>x</title><meta property="og:image" content="javascript:alert(1)">', 'https://example.com/');
        $this->assertNull($data['image_url']);
    }

    public function test_editing_the_link_away_removes_the_card(): void
    {
        Http::fake(['https://example.com/*' => $this->html()]);
        $message = Message::create(['conversation_id' => $this->chat->id, 'sender_id' => $this->me->id,
            'body' => 'https://example.com/a', 'type' => 'text']);
        app(LinkPreviewFetcher::class)->attachTo($message);
        $this->assertNotNull($message->fresh()->link_preview_id);

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->call('startEdit', $message->id)
            ->set('editBody', 'link hata diya')
            ->call('updateMessage')
            ->assertDispatched('link-preview-needed');

        $this->actingAs($this->me)
            ->postJson(route('chat.link-preview', $message->id))
            ->assertJson(['changed' => true, 'showable' => false]);

        $this->assertNull($message->fresh()->link_preview_id);
        $this->assertSame(1, LinkPreview::count());   // the cached page stays for others
    }
}
