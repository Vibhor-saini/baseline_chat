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

class DraftTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private Conversation $withAsha;
    private Conversation $withRavi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->me       = $this->user('Me');
        $this->withAsha = $this->chat($this->user('Asha'));
        $this->withRavi = $this->chat($this->user('Ravi'));
    }

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function chat(User $other): Conversation
    {
        $c = Conversation::create([
            'user_one_id' => $this->me->id, 'user_two_id' => $other->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);
        Message::create(['conversation_id' => $c->id, 'sender_id' => $other->id, 'body' => 'hi', 'type' => 'text']);
        return $c;
    }

    private function storedDraft(Conversation $c): ?string
    {
        return DB::table('conversation_user')
            ->where('conversation_id', $c->id)->where('user_id', $this->me->id)
            ->value('draft');
    }

    public function test_draft_survives_switching_chats_and_a_page_reload(): void
    {
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->withAsha->id)
            ->set('body', 'Half written note')
            ->call('selectConversation', $this->withRavi->id)
            ->assertSet('body', '')
            ->assertSee('Draft:');

        $this->assertSame('Half written note', $this->storedDraft($this->withAsha));

        // A fresh page load still has it
        Livewire::actingAs($this->me)->test(Chat::class)
            ->assertSee('Half written note')
            ->call('selectConversation', $this->withAsha->id)
            ->assertSet('body', 'Half written note');
    }

    public function test_typing_saves_and_sending_or_clearing_removes_it(): void
    {
        $page = Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->withAsha->id)
            ->set('body', 'still typing')
            ->call('saveDraft');

        $this->assertSame('still typing', $this->storedDraft($this->withAsha));

        $page->call('sendMessage');
        $this->assertNull($this->storedDraft($this->withAsha));

        $page->set('body', 'again')->call('saveDraft')->set('body', '   ')->call('saveDraft');
        $this->assertNull($this->storedDraft($this->withAsha));
    }

    public function test_mark_unread_keeps_the_draft_and_delete_chat_drops_it(): void
    {
        $page = Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->withAsha->id)
            ->set('body', 'keep me')
            ->call('markAsUnread', $this->withAsha->id);

        $this->assertSame('keep me', $this->storedDraft($this->withAsha));

        $page->call('deleteConversation', $this->withAsha->id);
        $this->assertNull($this->storedDraft($this->withAsha));
    }
}
