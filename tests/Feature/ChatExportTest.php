<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class ChatExportTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->me   = $this->user('Me');
        $this->asha = $this->user('Asha');
        $this->chat = Conversation::create([
            'user_one_id' => $this->me->id, 'user_two_id' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);
    }

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function say(User $from, array $attrs): Message
    {
        return Message::create(array_merge([
            'conversation_id' => $this->chat->id, 'sender_id' => $from->id, 'type' => 'text', 'body' => '',
        ], $attrs));
    }

    private function export(?User $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as ?? $this->me)->get(route('chat.export', $this->chat->id));
    }

    public function test_chat_downloads_as_a_text_file_with_every_kind_of_message(): void
    {
        $hello = $this->say($this->asha, ['body' => "Hello\nsecond line"]);
        $hello->forceFill(['created_at' => '2026-12-22 10:05:00'])->save();
        $this->say($this->me, ['body' => 'Reply here', 'reply_to_id' => $hello->id, 'edited_at' => now()]);
        $this->say($this->me, ['type' => 'image', 'file_path' => 'chat-files/a.png', 'file_name' => 'beach.png', 'body' => 'Look']);
        $this->say($this->asha, ['type' => 'file', 'file_path' => 'chat-files/r.pdf', 'file_name' => 'report.pdf']);
        $this->say($this->asha, ['type' => 'voice', 'file_path' => 'chat-files/v.webm', 'file_name' => 'Voice message.webm', 'duration' => 12]);
        $this->say($this->me, ['body' => 'Oops'])->delete();

        $res = $this->export()->assertOk();

        $this->assertStringContainsString('text/plain', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('Chat with Asha - ', $res->headers->get('Content-Disposition'));

        $text = $res->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}Chat with Asha", $text);
        $this->assertStringContainsString("[22/12/2026, 10:05 AM] Asha: Hello\r\nsecond line", $text);
        $this->assertStringContainsString('Me: (reply to Asha: "Hello second line") Reply here (edited)', $text);
        $this->assertStringContainsString('Me: 📷 Photo: beach.png http://localhost/storage/chat-files/a.png Look', $text);
        $this->assertStringContainsString('Asha: 📎 File: report.pdf http://localhost/storage/chat-files/r.pdf', $text);
        $this->assertStringContainsString('Asha: 🎤 Voice message (0:12) http://localhost/storage/chat-files/v.webm', $text);
        $this->assertStringContainsString('Me: This message was deleted', $text);
        $this->assertStringNotContainsString('Oops', $text);
    }

    public function test_messages_cleared_with_delete_chat_are_left_out(): void
    {
        $old = $this->say($this->asha, ['body' => 'Old secret']);
        DB::table('conversation_user')->insert([
            'conversation_id' => $this->chat->id, 'user_id' => $this->me->id, 'last_seen_message_id' => $old->id,
        ]);
        $this->say($this->asha, ['body' => 'New one']);

        $text = $this->export()->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Old secret', $text);
        $this->assertStringContainsString('New one', $text);
    }

    public function test_the_other_person_still_gets_what_only_i_cleared(): void
    {
        $old = $this->say($this->asha, ['body' => 'Old secret']);
        DB::table('conversation_user')->insert([
            'conversation_id' => $this->chat->id, 'user_id' => $this->me->id, 'last_seen_message_id' => $old->id,
        ]);

        $text = $this->export($this->asha)->assertOk()->streamedContent();
        $this->assertStringContainsString('Old secret', $text);
        $this->assertStringContainsString('Chat with Me', $text);
    }

    public function test_someone_outside_the_chat_cannot_export_it(): void
    {
        $this->say($this->asha, ['body' => 'Private']);

        $this->export($this->user('Stranger'))->assertNotFound();
    }

    public function test_signed_out_visitors_are_sent_to_login(): void
    {
        $this->get(route('chat.export', $this->chat->id))->assertRedirect(route('login'));
    }

    public function test_an_empty_chat_says_so(): void
    {
        $this->assertStringContainsString('There are no messages in this chat.', $this->export()->streamedContent());
    }

    public function test_chat_menu_has_the_export_link(): void
    {
        Livewire::actingAs($this->me)->test(Chat::class)
            ->assertSeeHtml(route('chat.export', $this->chat->id))
            ->assertSee('Export chat');
    }
}
