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

class StarredMessageTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $friend;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->me     = $this->user('Me');
        $this->friend = $this->user('Friend');
        $this->chat   = $this->conversation($this->me, $this->friend);
    }

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function conversation(User $a, User $b): Conversation
    {
        return Conversation::create([
            'user_one_id' => $a->id, 'user_two_id' => $b->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);
    }

    private function message(User $from, string $body, ?Conversation $in = null): Message
    {
        return Message::create([
            'conversation_id' => ($in ?? $this->chat)->id, 'sender_id' => $from->id, 'body' => $body, 'type' => 'text',
        ]);
    }

    private function starredIds($page): array
    {
        return array_map(fn ($m) => $m->id, $page->instance()->starredMessages);
    }

    public function test_star_shows_in_the_chat_and_in_the_starred_list_only_for_me(): void
    {
        $wifi = $this->message($this->friend, 'WiFi password is blue-sky-42');
        $this->message($this->friend, 'other message');

        $page = Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->call('toggleStar', $wifi->id)
            ->assertSet('starredInChat', [$wifi->id])
            ->assertSeeHtml('class="msg-star"')
            ->assertSee('Unstar');

        $page->call('openStarred')
            ->assertSet('activeScreen', 'starred')
            ->assertSee('WiFi password is blue-sky-42')
            ->assertSee('in chat with Friend');

        // The friend has nothing starred
        $friendPage = Livewire::actingAs($this->friend)->test(Chat::class)->call('openStarred');
        $this->assertSame([], $this->starredIds($friendPage));
        $friendPage->assertSee('No starred messages');

        // Unstar
        Livewire::actingAs($this->me)->test(Chat::class)->call('toggleStar', $wifi->id)->call('openStarred')
            ->assertDontSee('WiFi password is blue-sky-42');
        $this->assertSame(0, DB::table('starred_messages')->count());
    }

    public function test_cannot_star_a_message_from_someone_elses_chat_or_a_deleted_one(): void
    {
        $stranger = $this->user('Stranger');
        $other    = $this->conversation($this->friend, $stranger);
        $secret   = $this->message($stranger, 'not yours', $other);

        $gone = $this->message($this->friend, 'deleted later');
        $gone->delete();

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('toggleStar', $secret->id)
            ->call('toggleStar', $gone->id);

        $this->assertSame(0, DB::table('starred_messages')->count());
    }

    public function test_starred_list_hides_deleted_and_cleared_messages_and_spans_chats(): void
    {
        $other  = $this->conversation($this->me, $this->user('Third'));
        $a      = $this->message($this->friend, 'from first chat');
        $b      = $this->message($this->me, 'from second chat', $other);
        $later  = $this->message($this->friend, 'deleted after starring');

        $page = Livewire::actingAs($this->me)->test(Chat::class);
        foreach ([$a, $b, $later] as $m) $page->call('toggleStar', $m->id);
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $later->id], $this->starredIds($page->call('openStarred')));

        $later->delete();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->starredIds($page->call('openStarred')));

        // "Delete chat" on the first chat hides its starred messages too
        $page->call('deleteConversation', $this->chat->id);
        $this->assertSame([$b->id], $this->starredIds($page->call('openStarred')));
    }
}
