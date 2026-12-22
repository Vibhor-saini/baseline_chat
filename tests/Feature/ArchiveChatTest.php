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

class ArchiveChatTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;
    private Conversation $withAsha;
    private Conversation $withRavi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->me       = $this->user('Me');
        $this->asha     = $this->user('Asha');
        $this->withAsha = $this->chat($this->asha);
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

    private function ids(array $convs): array
    {
        return array_map(fn ($c) => $c->id, $convs);
    }

    public function test_archive_moves_chat_to_archived_and_unarchive_brings_it_back(): void
    {
        $page = Livewire::actingAs($this->me)->test(Chat::class)
            ->call('toggleFavorite', $this->withAsha->id)
            ->call('archiveConversation', $this->withAsha->id);

        $this->assertSame([$this->withAsha->id], $this->ids($page->get('archived')));
        $this->assertNotContains($this->withAsha->id, $this->ids($page->get('conversations')));
        $this->assertSame([], $page->get('favorites'));   // archiving drops the favourite
        $page->assertSee('Archived (1)');

        // Still archived after a page reload
        $reload = Livewire::actingAs($this->me)->test(Chat::class);
        $this->assertSame([$this->withAsha->id], $this->ids($reload->get('archived')));

        $reload->call('unarchiveConversation', $this->withAsha->id);
        $this->assertSame([], $reload->get('archived'));
        $this->assertContains($this->withAsha->id, $this->ids($reload->get('conversations')));
        $reload->assertDontSee('Archived (');
    }

    public function test_new_message_keeps_chat_archived_and_counts_unread(): void
    {
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('archiveConversation', $this->withAsha->id);

        Message::create(['conversation_id' => $this->withAsha->id, 'sender_id' => $this->asha->id, 'body' => 'are you there', 'type' => 'text']);

        $page = Livewire::actingAs($this->me)->test(Chat::class);
        $this->assertSame([$this->withAsha->id], $this->ids($page->get('archived')));
        $this->assertGreaterThan(0, $page->get('unreadCounts')[$this->withAsha->id]);
        $page->assertSeeHtml('conv-archived-unread');

        // Archiving is per user: Asha still sees the chat in her main list
        $hers = Livewire::actingAs($this->asha)->test(Chat::class);
        $this->assertSame([], $hers->get('archived'));
        $this->assertContains($this->withAsha->id, $this->ids($hers->get('conversations')));
    }

    public function test_cannot_archive_someone_elses_chat_and_deleted_chat_returns_unarchived(): void
    {
        $stranger = $this->user('Stranger');
        Livewire::actingAs($stranger)->test(Chat::class)
            ->call('archiveConversation', $this->withAsha->id);
        $this->assertFalse(DB::table('conversation_user')->where('user_id', $stranger->id)->exists());

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('archiveConversation', $this->withRavi->id)
            ->call('deleteConversation', $this->withRavi->id);

        $this->assertFalse((bool) DB::table('conversation_user')
            ->where('conversation_id', $this->withRavi->id)->where('user_id', $this->me->id)
            ->value('is_archived'));
    }
}
