<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** A link stays clickable when its message is forwarded. */
class ForwardedLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        [$this->me, $asha] = array_map(fn ($name) => User::create([
            'name' => $name, 'email' => "$name@example.com", 'password' => 'password', 'is_admin' => false, 'account_status' => 'active',
        ])->fresh(), ['Me', 'Asha']);
        $this->chat = Conversation::create([
            'user_one_id' => $this->me->id, 'user_two_id' => $asha->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);
    }

    private function forwarded(string $body, string $extra = '')
    {
        $message = Message::create(['conversation_id' => $this->chat->id, 'sender_id' => $this->me->id, 'body' => $body, 'type' => 'text']);

        return Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $this->chat->id)
            ->call('openForwardModal', $message->id)->set('forwardExtraText', $extra)->call('forwardTo', $this->chat->id);
    }

    private function card(string $html, string $class): string
    {
        $this->assertSame(1, preg_match('/<(p|div) class="' . $class . '">(.*?)<\/\1>/s', $html, $found), "$class not found");
        return $found[2];
    }

    public function test_links_in_the_card_and_the_extra_text_can_be_opened(): void
    {
        $html = $this->forwarded('Join: https://example.com/join/abc', 'also https://example.org/x')->html();

        $this->assertStringContainsString('<a class="msg-link" href="https://example.com/join/abc"', $this->card($html, 'fwd-chat-body'));
        $this->assertStringContainsString('<a class="msg-link" href="https://example.org/x"', $this->card($html, 'fwd-extra-text'));
    }

    public function test_a_long_text_too_and_its_html_stays_text(): void
    {
        $html = $this->forwarded(str_repeat('long text ', 30) . 'https://example.com/a <img src=x onerror=alert(1)>')->html();

        $card = $this->card($html, 'msg-text-wrap" id="msg-wrap-fwd-\d+');
        $this->assertStringContainsString('<a class="msg-link" href="https://example.com/a"', $card);
        $this->assertStringContainsString('&lt;img src=x', $card);
        $this->assertStringNotContainsString('<img', $card);
    }
}
