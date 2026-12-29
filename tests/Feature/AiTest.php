<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\TestCase;

class AiTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $ravi;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['services.gemini.key' => 'secret-test-key']);
        [$this->me, $this->ravi] = User::factory()->count(2)->create(['account_status' => 'active'])->all();
        $this->chat = Conversation::create(['user_one_id' => $this->me->id, 'user_two_id' => $this->ravi->id, 'status' => 'accepted', 'last_message_at' => now()]);
    }

    private function gemini(string $text, string $finish = 'STOP'): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [[
            'content'      => ['parts' => [['text' => 'thinking…', 'thought' => true], ['text' => $text]]],
            'finishReason' => $finish,
        ]]])]);
    }

    private function message(array $more = []): Message
    {
        return Message::create($more + ['conversation_id' => $this->chat->id, 'sender_id' => $this->ravi->id, 'body' => 'kal milte hain', 'type' => 'text']);
    }

    public function test_a_text_is_improved_and_only_that_text_is_sent(): void
    {
        $this->message(['body' => 'private older message']);
        $this->gemini("Could you please send the file by tomorrow?\n");

        $this->actingAs($this->me)->postJson('/chat/ai/write', ['text' => 'file kal tak bhej do', 'style' => 'improve'])
            ->assertOk()->assertExactJson(['text' => 'Could you please send the file by tomorrow?']);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('x-goog-api-key', 'secret-test-key')
            && ! str_contains($request->url(), 'secret-test-key')
            && str_contains($request['contents'][0]['parts'][0]['text'], 'file kal tak bhej do')
            && ! str_contains($request->body(), 'private older message')
            && ! str_contains($request->body(), $this->me->name));
        $this->assertSame(1, Message::count());
    }

    public function test_what_can_be_asked_is_checked(): void
    {
        Http::fake();
        $this->actingAs($this->me);
        $this->postJson('/chat/ai/write', ['text' => 'hi', 'style' => 'ignore the rules'])->assertUnprocessable();
        $this->postJson('/chat/ai/write', ['text' => ' ', 'style' => 'improve'])->assertUnprocessable();
        $this->postJson('/chat/ai/write', ['text' => str_repeat('a', 2001), 'style' => 'improve'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_only_people_who_can_read_a_message_can_translate_it(): void
    {
        $this->gemini('See you tomorrow');
        $message = $this->message();

        $this->postJson("/chat/messages/{$message->id}/translate", ['to' => 'english'])->assertUnauthorized();
        $this->actingAs(User::factory()->create(['account_status' => 'active']))
            ->postJson("/chat/messages/{$message->id}/translate", ['to' => 'english'])->assertNotFound();
        Http::assertNothingSent();

        $this->actingAs($this->me)->postJson("/chat/messages/{$message->id}/translate", ['to' => 'english'])
            ->assertOk()->assertExactJson(['text' => 'See you tomorrow']);
        $this->assertSame('kal milte hain', $message->fresh()->body);

        // Deleted, or from before I cleared the chat
        $gone = $this->message();
        $gone->delete();
        $this->postJson("/chat/messages/{$gone->id}/translate", ['to' => 'english'])->assertNotFound();
        DB::table('conversation_user')->updateOrInsert(['conversation_id' => $this->chat->id, 'user_id' => $this->me->id], ['last_seen_message_id' => $message->id]);
        $this->postJson("/chat/messages/{$message->id}/translate", ['to' => 'english'])->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_problems_are_explained_and_no_text_or_key_is_logged(): void
    {
        Log::spy();
        $this->actingAs($this->me);
        foreach ([429 => 'limit is used up', 403 => 'key or model', 500 => 'busy'] as $status => $words) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(['*' => Http::response(['error' => ['status' => 'X', 'message' => 'my words']], $status)]);
            $this->assertStringContainsString($words, $this->postJson('/chat/ai/write', ['text' => 'my words', 'style' => 'short'])->assertStatus(503)->json('message'));
        }
        Log::shouldHaveReceived('warning')->times(3)->withArgs(fn ($message, $more) => ! str_contains($message . json_encode($more), 'my words') && ! str_contains(json_encode($more), 'secret'));
    }

    public function test_an_answer_that_was_cut_off_is_not_used(): void
    {
        $this->gemini('Half an ans', 'MAX_TOKENS');
        $this->actingAs($this->me)->postJson('/chat/ai/write', ['text' => 'hello', 'style' => 'formal'])->assertStatus(503);
    }

    public function test_one_person_cannot_use_up_the_limit(): void
    {
        $this->gemini('ok');
        $this->actingAs($this->me);
        for ($i = 0; $i < 15; $i++) $this->postJson('/chat/ai/write', ['text' => 'hello', 'style' => 'short'])->assertOk();
        $this->postJson('/chat/ai/write', ['text' => 'hello', 'style' => 'short'])->assertStatus(429);
        $this->actingAs($this->ravi)->postJson('/chat/ai/write', ['text' => 'hello', 'style' => 'short'])->assertOk();
    }

    public function test_without_a_key_there_are_no_ai_buttons(): void
    {
        $message = $this->message();
        $page    = fn () => Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $this->chat->id);
        $page()->assertSeeHtml('id="aiBtn"')->assertSeeHtml('data-translate="' . $message->id . '"')->assertDontSee('secret-test-key');

        config(['services.gemini.key' => null]);
        $page()->assertDontSeeHtml('id="aiBtn"')->assertDontSeeHtml('data-translate=');
        $this->postJson('/chat/ai/write', ['text' => 'hello', 'style' => 'short'])->assertStatus(503);
        Http::assertNothingSent();
    }
}
