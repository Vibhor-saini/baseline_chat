<?php

namespace Tests\Feature;

use App\Events\ConversationUpdated;
use App\Events\PendingRequestUpdated;
use App\Livewire\Chat\Index as Chat;
use App\Livewire\Chat\PendingCount;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

/** Finding a person, sending them a chat request, and their answer. */
class ChatRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Event::fake([PendingRequestUpdated::class, ConversationUpdated::class]);
        $this->me   = $this->user('Me');
        $this->asha = $this->user('Asha');
    }

    private function user(string $name, bool $admin = false): User
    {
        return User::create([
            'name' => $name, 'email' => strtolower($name) . '@example.com', 'password' => 'password',
            'is_admin' => $admin, 'account_status' => 'active',
        ])->fresh();
    }

    private function page(User $user)
    {
        return Livewire::actingAs($user)->test(Chat::class);
    }

    private function send(string $note = 'Hi, I am from Sales'): Conversation
    {
        $this->page($this->me)->call('writeRequest', $this->asha->id)->set('requestNote', $note)->call('sendRequest')->assertHasNoErrors();

        return Conversation::where('user_one_id', $this->me->id)->where('user_two_id', $this->asha->id)->firstOrFail();
    }

    /** Everyone also has a chat with themselves, which is not counted. */
    private function requests(): int
    {
        return Conversation::whereColumn('user_one_id', '!=', 'user_two_id')->count();
    }

    private function told(string $kind, User $user): void
    {
        Event::assertDispatched(PendingRequestUpdated::class, fn ($e) => $e->kind === $kind && $e->userId === $user->id);
    }

    public function test_the_search_shows_what_can_be_done(): void
    {
        $this->user('Boss', admin: true);
        $this->page($this->me)->set('search', 'Ash')->assertSee('Send request')->assertDontSee('asha@example.com')
            ->set('search', 'ASHA@example.com')->assertSee('Send request')->assertSee('asha@example.com')   // they typed it
            ->set('search', 'Boss')->assertSee('Start chat')
            ->set('search', 'nobody here')->assertSee('Nobody found');

        $request = $this->send();
        $this->page($this->me)->set('search', 'Asha')->assertSee('Request sent, waiting for an answer')->assertSee('View request');
        $this->page($this->asha)->set('search', 'Me')->assertSee('Wants to chat with you');

        $request->update(['status' => 'accepted']);
        $this->page($this->me)->set('search', 'Asha')->assertSee('Open chat');
    }

    public function test_a_request_is_written_sent_and_shown_on_both_sides(): void
    {
        $page = $this->page($this->me)->call('writeRequest', $this->asha->id)
            ->assertSee('Send a chat request')->assertSet('requestNote', 'Hi Asha');
        $this->assertSame(0, $this->requests());   // nothing is sent yet

        $page->set('requestNote', 'Hi, I am from Sales')->call('sendRequest')
            ->assertSet('requestTo', null)->assertSet('activeScreen', 'requests')->assertSet('requestTab', 'sent')
            ->assertSee('Asha')->assertSee('Hi, I am from Sales')->assertSee('Waiting for an answer');
        $this->told('sent', $this->asha);

        $this->page($this->asha)->assertSee('1 to answer')->call('openRequests')
            ->assertSet('requestTab', 'received')->assertSee('Hi, I am from Sales')->assertSee('Accept')
            ->assertDontSee('me@example.com');
        Livewire::actingAs($this->asha)->test(PendingCount::class)->assertSet('count', 1);
    }

    public function test_an_empty_note_says_hi_and_a_long_one_is_refused(): void
    {
        $this->page($this->me)->call('writeRequest', $this->asha->id)
            ->set('requestNote', str_repeat('a', 301))->call('sendRequest')->assertHasErrors('requestNote');
        $this->assertSame(0, $this->requests());

        $this->send('   ');
        $this->assertSame('Hi Asha', Message::first()->body);
    }

    public function test_accepting_opens_the_chat_and_tells_the_sender(): void
    {
        $request = $this->send();
        $this->page($this->asha)->call('acceptRequest', $request->id)
            ->assertSet('activeScreen', 'chat')->assertSet('selectedConversationId', $request->id)->assertSee('Hi, I am from Sales');

        $this->assertSame('accepted', $request->fresh()->status);
        $this->told('accepted', $this->me);
    }

    public function test_declining_removes_it_and_tells_the_sender(): void
    {
        $request = $this->send();
        $this->page($this->asha)->call('openRequests')->call('rejectRequest', $request->id)
            ->assertSet('activeScreen', 'requests')->assertSee('No new requests');

        $this->assertFalse(Conversation::whereKey($request->id)->exists());
        $this->told('declined', $this->me);
    }

    public function test_the_sender_can_cancel_it(): void
    {
        $request = $this->send();
        $asha    = $this->page($this->asha)->call('openRequests');

        $this->page($this->me)->call('openRequests')->assertSee('Withdraw')->call('withdrawRequest', $request->id)->assertSee('Nothing is waiting');
        $this->assertFalse(Conversation::whereKey($request->id)->exists());
        $this->told('withdrawn', $this->asha);

        $this->actingAs($this->asha);   // she clicks Accept on her old page
        $asha->call('acceptRequest', $request->id)->assertDispatched('drop-send-error')->assertSet('activeScreen', 'requests');
    }

    public function test_an_old_page_cannot_delete_an_accepted_chat(): void
    {
        $chat = $this->send();
        $chat->update(['status' => 'accepted']);

        $this->page($this->asha)->call('rejectRequest', $chat->id);
        $this->page($this->me)->call('withdrawRequest', $chat->id);
        $this->assertTrue(Conversation::whereKey($chat->id)->exists());
        $this->assertSame(1, $chat->messages()->count());
    }

    public function test_only_the_right_person_can_answer_or_cancel(): void
    {
        $request  = $this->send();
        $stranger = $this->user('Stranger');

        $this->page($this->me)->call('acceptRequest', $request->id)->assertForbidden();
        $this->page($this->me)->call('rejectRequest', $request->id)->assertForbidden();
        $this->page($this->asha)->call('withdrawRequest', $request->id)->assertForbidden();
        $this->page($stranger)->call('acceptRequest', $request->id)->assertForbidden();
        $this->assertSame('pending', $request->fresh()->status);
    }

    public function test_when_both_ask_the_second_one_sees_the_request(): void
    {
        $this->send();
        $this->page($this->asha)->call('writeRequest', $this->me->id)
            ->assertSet('requestTo', null)->assertSet('activeScreen', 'requests')->assertSet('requestTab', 'received');
        $this->assertSame(1, $this->requests());
    }

    public function test_shared_groups_help_to_know_the_person(): void
    {
        foreach (['Design Team' => [$this->me, $this->asha], 'Secret Club' => [$this->me]] as $name => $people) {
            $group = Conversation::create(['is_group' => true, 'name' => $name, 'status' => 'accepted', 'last_message_at' => now()]);
            foreach ($people as $person) $group->members()->attach($person->id, ['role' => 'member']);
        }
        $this->send();
        $this->page($this->asha)->call('openRequests')->assertSee('Also in Design Team')->assertDontSee('Secret Club');
    }
}
