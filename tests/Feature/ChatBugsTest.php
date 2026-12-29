<?php

namespace Tests\Feature;

use App\Events\MessageDeleted;
use App\Livewire\Admin\Users\Create as AdminCreate;
use App\Livewire\Admin\Users\Edit as AdminEdit;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Regression tests for issues 8–21 of the December 2026 feature test report. */
class ChatBugsTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $friend;
    private User $other;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('public');

        $this->me     = $this->user('Me');
        $this->friend = $this->user('Friend');
        $this->other  = $this->user('Other');
        $this->chat   = $this->conversation($this->me, $this->friend);
    }

    private function user(string $name, array $extra = []): User
    {
        return User::create($extra + [
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function conversation(User $a, User $b, string $status = 'accepted'): Conversation
    {
        return Conversation::create([
            'user_one_id' => $a->id, 'user_two_id' => $b->id,
            'status' => $status, 'last_message_at' => now(),
        ]);
    }

    private function message(User $from, array $extra = []): Message
    {
        return Message::create($extra + [
            'conversation_id' => $this->chat->id, 'sender_id' => $from->id, 'body' => 'hello', 'type' => 'text',
        ]);
    }

    private function fileMessage(User $from, string $type = 'file'): Message
    {
        Storage::disk('public')->put('chat-files/abc123.pdf', 'x');

        return $this->message($from, [
            'body' => '', 'type' => $type, 'file_path' => 'chat-files/abc123.pdf', 'file_name' => 'Invoice.pdf',
        ]);
    }

    private function page(?User $as = null)
    {
        return Livewire::actingAs($as ?? $this->me)->test(Chat::class);
    }

    private function openChat(?User $as = null)
    {
        return $this->page($as)->call('selectConversation', $this->chat->id);
    }

    private function ids($page): array
    {
        return array_map(fn ($m) => $m->id, $page->get('messages'));
    }

    // 8
    public function test_cannot_send_message_before_request_is_accepted(): void
    {
        $pending = $this->conversation($this->me, $this->other, 'pending');

        foreach ([[$this->me, 'sent'], [$this->other, 'received']] as [$user, $tab]) {
            Livewire::actingAs($user)->withQueryParams(['conversation' => $pending->id])->test(Chat::class)
                ->assertSet('activeScreen', 'requests')->assertSet('requestTab', $tab)
                ->set('body', 'too early')
                ->call('sendMessage');
        }

        $this->assertDatabaseMissing('messages', ['body' => 'too early']);
    }

    public function test_can_chat_once_request_is_accepted(): void
    {
        $pending = $this->conversation($this->me, $this->other, 'pending');

        $this->page($this->other)->call('acceptRequest', $pending->id)
            ->assertSet('activeScreen', 'chat')->set('body', 'hi there')->call('sendMessage');

        $this->assertDatabaseHas('messages', ['body' => 'hi there', 'conversation_id' => $pending->id]);
    }

    // 9
    public function test_cannot_forward_into_a_pending_request(): void
    {
        $pending = $this->conversation($this->me, $this->other, 'pending');
        $msg     = $this->message($this->friend);

        $this->openChat()->call('openForwardModal', $msg->id)->call('forwardTo', $pending->id)->assertForbidden();

        $this->assertSame(0, $pending->messages()->count());
    }

    // 10 + 11
    public function test_forwarded_file_keeps_its_name_and_survives_deleting_the_original(): void
    {
        $target   = $this->conversation($this->me, $this->other);
        $original = $this->fileMessage($this->me);

        $page = $this->openChat()
            ->call('openForwardModal', $original->id)->call('forwardTo', $target->id)
            ->call('forwardMessageDirect', $original->id, $target->id);
        $copies = $target->messages()->get();
        $this->assertSame(['Invoice.pdf', 'Invoice.pdf'], $copies->pluck('file_name')->all());

        $page->call('deleteMessage', $original->id);
        Storage::disk('public')->assertExists('chat-files/abc123.pdf');
        $page->call('selectConversation', $target->id)->assertSee('Invoice.pdf')->assertDontSeeHtml('<em>This message was deleted</em>');

        // The file goes once nothing uses it any more
        $page->call('deleteMessage', $copies[0]->id);
        Storage::disk('public')->assertExists('chat-files/abc123.pdf');
        $page->call('deleteMessage', $copies[1]->id);
        Storage::disk('public')->assertMissing('chat-files/abc123.pdf');
    }

    // 12
    public function test_forward_brings_back_chat_the_recipient_deleted(): void
    {
        $msg = $this->message($this->me);
        $chats = fn () => array_column($this->page($this->friend)->get('conversations'), 'id');
        $this->page($this->friend)->call('deleteConversation', $this->chat->id);
        $this->assertNotContains($this->chat->id, $chats());

        $this->openChat()->call('openForwardModal', $msg->id)->call('forwardTo', $this->chat->id);

        $this->assertContains($this->chat->id, $chats());
    }

    public function test_deleting_a_file_notifies_the_other_person(): void
    {
        Event::fake([MessageDeleted::class]);
        $msg = $this->fileMessage($this->me);

        $this->openChat()->call('deleteMessage', $msg->id)->call('setActiveTab', 'files')->assertDontSee('Invoice.pdf');

        Event::assertDispatched(MessageDeleted::class, fn ($e) => $e->recipientIds === [$this->friend->id]);
        Storage::disk('public')->assertMissing('chat-files/abc123.pdf');
    }

    // 14
    public function test_messages_sent_in_the_same_second_stay_in_order_without_duplicates(): void
    {
        $this->freezeSecond();
        $all = collect(range(1, 130))->map(fn ($i) => $this->message($this->friend, ['body' => "m$i"])->id)->all();

        $page = $this->openChat();
        $this->assertSame(array_slice($all, -50), $this->ids($page));

        $page->call('loadOlderMessages');
        $this->assertSame(array_slice($all, -100), $this->ids($page));

        $page->call('loadOlderMessages');
        $this->assertSame($all, $this->ids($page));
        $page->assertSet('hasMoreMessages', false);
    }

    public function test_scrolling_up_after_a_jump_has_no_duplicates(): void
    {
        $all = collect(range(1, 120))->map(fn () => $this->message($this->friend)->id)->all();

        $page = $this->openChat()->call('loadMessageContext', $all[59])->call('loadOlderMessages');
        // The jump shows 40 messages up to the target and 20 after it

        $this->assertSame(array_slice($all, 0, 80), $this->ids($page));
        $page->assertSet('hasMoreMessages', false);
    }

    // 15
    public function test_unread_badge_ignores_messages_cleared_by_delete_chat(): void
    {
        $this->message($this->friend);
        $this->message($this->friend);
        $this->page()->call('deleteConversation', $this->chat->id);

        $this->openChat($this->friend)->set('body', 'new one')->call('sendMessage');

        $this->assertSame(1, (int) $this->page()->get('conversations')[0]->unread_count);
    }

    // 16
    public function test_jump_to_message_does_not_show_messages_cleared_by_delete_chat(): void
    {
        $old = $this->message($this->friend, ['body' => 'cleared message']);
        $this->page()->call('deleteConversation', $this->chat->id);
        $new = $this->message($this->friend, ['body' => 'new message']);

        $page = $this->openChat()->call('loadMessageContext', $old->id);
        $this->assertSame([$new->id], $this->ids($page));

        $page->call('loadMessageContext', $new->id);
        $this->assertSame([$new->id], $this->ids($page));
    }

    public function test_sidebar_search_ignores_messages_cleared_by_delete_chat(): void
    {
        $this->message($this->friend, ['body' => 'old pineapple']);
        $this->page()->call('deleteConversation', $this->chat->id);
        $this->openChat($this->friend)->set('body', 'fresh mango')->call('sendMessage');

        $found = fn (User $as, string $term) => count($this->page($as)->set('conversationSearch', $term)->get('conversations'));

        $this->assertSame(0, $found($this->me, 'pineapple'));
        $this->assertSame(1, $found($this->me, 'mango'));
        $this->assertSame(1, $found($this->friend, 'pineapple')); // only cleared for me
    }

    public function test_search_results_send_the_time_in_utc_for_the_browser_to_convert(): void
    {
        $msg = $this->message($this->friend, ['body' => 'find me']);

        $result = $this->openChat()->set('msgSearch', 'find me')->get('msgSearchResults')[0];

        $this->assertSame($msg->created_at->toISOString(), $result['raw_date']);
        $this->assertArrayNotHasKey('date_short', $result);
    }

    // 17
    public function test_starting_a_chat_with_yourself_opens_your_own_chat(): void
    {
        $page = $this->page();
        $own  = Conversation::selfChatOf($this->me->id);
        $page->call('startConversation', $this->me->id)->assertSet('selectedConversationId', $own->id);

        $this->assertSame([$this->chat->id, $own->id], Conversation::pluck('id')->all());
    }

    // 18
    public function test_cannot_find_or_request_suspended_users(): void
    {
        $blocked = $this->user('Zed Suspended', ['account_status' => 'suspended']);
        $ok = $this->user('Zed Active');

        $found = $this->page()->set('search', 'Zed')->get('searchResults');
        $this->assertSame([$ok->id], array_column($found, 'id'));

        $this->page()->call('startConversation', $blocked->id);
        $this->assertFalse($this->me->hasConversationWith($blocked->id));

        $this->page()->call('startConversation', $ok->id);
        $this->assertTrue($this->me->hasConversationWith($ok->id));
    }

    // 19
    public function test_admin_cannot_suspend_or_demote_themselves(): void
    {
        $admin = $this->user('Admin', ['is_admin' => true]);
        $edit  = fn (User $u) => Livewire::actingAs($admin)->test(AdminEdit::class, ['user' => $u]);

        $edit($admin)->set('account_status', 'suspended')->call('update')->assertHasErrors('account_status');
        $edit($admin)->set('is_admin', false)->call('update')->assertHasErrors('is_admin');
        $this->assertSame('active', $admin->fresh()->account_status);
        $this->assertTrue($admin->fresh()->is_admin);

        $edit($admin)->set('name', 'Renamed')->call('update')->assertHasNoErrors();
        $edit($this->me)->set('name', 'Someone')->set('account_status', 'suspended')->call('update')->assertHasNoErrors();
        $this->assertSame('suspended', $this->me->fresh()->account_status);
    }

    // 20
    public function test_password_rules_are_the_same_everywhere(): void
    {
        $admin  = $this->user('Admin', ['is_admin' => true]);
        $create = fn (string $pw) => Livewire::actingAs($admin)->test(AdminCreate::class)
            ->set('name', 'New Person')->set('email', 'new@example.com')->set('password', $pw)->call('save');
        $edit = fn (string $pw) => Livewire::actingAs($admin)->test(AdminEdit::class, ['user' => $this->me])
            ->set('name', 'Someone')->set('password', $pw)->call('update');

        $create('1234567')->assertHasErrors('password');
        $create('12345678')->assertHasNoErrors();

        $edit('1234567')->assertHasErrors('password');
        $edit('')->assertHasNoErrors();
        $this->assertTrue(Hash::check('password', $this->me->fresh()->password));
        $edit('12345678')->assertHasNoErrors();
        $this->assertTrue(Hash::check('12345678', $this->me->fresh()->password));
    }

    // 21
    public function test_attach_button_and_drag_drop_accept_the_same_file_types(): void
    {
        $file = fn (string $ext) => UploadedFile::fake()->create("doc.$ext", 10);

        foreach (['pdf', 'docx', 'ppt', 'pptx', 'txt', 'zip', 'rar'] as $ext) {
            $this->openChat()->set('incoming', $file($ext))->call('sendMessage')->assertHasNoErrors();
            $this->openChat()->set('dropAttachment', $file($ext))->call('sendDroppedFile', $this->chat->id)->assertHasNoErrors();
        }
        $this->assertSame(14, Message::where('type', 'file')->count());

        // Rejected files explain why, in the page and to the drag-and-drop code
        $big = UploadedFile::fake()->create('big.pdf', 6000);
        $this->openChat()->set('incoming', $big)->assertSet('attachments', [])->assertSee('too big')
            ->set('body', 'just text')->call('sendMessage')->assertHasNoErrors()->assertDontSee('too big');
        $this->openChat()->set('incoming', $file('exe'))->assertSee('That file type');
        $this->openChat()->set('dropAttachment', $big)->call('sendDroppedFile', $this->chat->id)
            ->assertReturned(false)->assertDispatched('drop-send-error', message: 'That file is too big. Files can be up to 5 MB.');
        $this->openChat()->set('dropAttachment', $file('pdf'))->call('sendDroppedFile', $this->chat->id)->assertReturned(true);
        $this->openChat()->call('_uploadErrored', 'incoming', null, false)->assertSee('up to 5 MB');

        // A file slipped straight into the waiting list is still checked on Send
        $this->openChat()->set('attachments', [$file('exe')])->call('sendMessage')->assertHasErrors('attachments');
        $this->openChat()->set('dropAttachment', $file('exe'))->call('sendDroppedFile', $this->chat->id)->assertHasErrors('dropAttachment');
    }
}
