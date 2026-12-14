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
            'is_admin' => false, 'is_active' => true, 'account_status' => 'active',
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

        foreach ([[$this->me, 'sent-requests'], [$this->other, 'request-preview']] as [$user, $screen]) {
            Livewire::actingAs($user)->withQueryParams(['conversation' => $pending->id])->test(Chat::class)
                ->assertSet('activeScreen', $screen)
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
        $this->page($this->friend)->call('deleteConversation', $this->chat->id)->assertSet('conversations', []);

        $this->openChat()->call('openForwardModal', $msg->id)->call('forwardTo', $this->chat->id);

        $this->assertCount(1, $this->page($this->friend)->get('conversations'));
    }

    // 10 + 13
    public function test_bulk_delete_notifies_the_other_person_and_keeps_shared_files(): void
    {
        $target = $this->conversation($this->me, $this->other);

        foreach (['file' => ['selectedFileIds', 'deleteSelectedFiles'], 'image' => ['selectedPhotoIds', 'deleteSelectedPhotos']] as $type => [$property, $action]) {
            Event::fake([MessageDeleted::class]);
            $msg = $this->fileMessage($this->me, $type);

            $this->openChat()->call('forwardMessageDirect', $msg->id, $target->id)
                ->set($property, [$msg->id])->call($action);

            $this->assertDatabaseMissing('messages', ['id' => $msg->id]);
            Event::assertDispatched(MessageDeleted::class, fn ($e) => $e->recipientId === $this->friend->id);
            Storage::disk('public')->assertExists('chat-files/abc123.pdf');
        }
    }

    // 14
    public function test_messages_sent_in_the_same_second_stay_in_order_without_duplicates(): void
    {
        $this->freezeSecond();
        $all = collect(range(1, 90))->map(fn ($i) => $this->message($this->friend, ['body' => "m$i"])->id)->all();

        $page = $this->openChat();
        $this->assertSame(array_slice($all, -50), $this->ids($page));

        $page->call('loadOlderMessages');
        $this->assertSame(array_slice($all, -80), $this->ids($page));

        $page->call('loadOlderMessages');
        $this->assertSame($all, $this->ids($page));
        $page->assertSet('hasMoreMessages', false);
    }

    public function test_scrolling_up_after_a_jump_has_no_duplicates(): void
    {
        $all = collect(range(1, 120))->map(fn () => $this->message($this->friend)->id)->all();

        $page = $this->openChat()->call('loadMessageContext', $all[59])->call('loadOlderMessages');

        $this->assertSame(array_slice($all, 0, 60), $this->ids($page));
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
    public function test_cannot_start_chat_with_yourself(): void
    {
        $this->page()->call('startConversation', $this->me->id);

        $this->assertSame(1, Conversation::count());
    }

    // 18
    public function test_cannot_find_or_request_suspended_or_disabled_users(): void
    {
        $blocked = [
            $this->user('Zed Suspended', ['account_status' => 'suspended']),
            $this->user('Zed Disabled', ['is_active' => false]),
        ];
        $ok = $this->user('Zed Active');

        $found = $this->page()->set('search', 'Zed')->get('searchResults');
        $this->assertSame([$ok->id], array_column($found, 'id'));

        foreach ($blocked as $user) {
            $this->page()->call('startConversation', $user->id);
        }
        $this->assertSame(1, Conversation::count());

        $this->page()->call('startConversation', $ok->id);
        $this->assertSame(2, Conversation::count());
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
            $this->openChat()->set('attachment', $file($ext))->call('sendMessage')->assertHasNoErrors();
            $this->openChat()->set('dropAttachment', $file($ext))->call('sendDroppedFile', $this->chat->id)->assertHasNoErrors();
        }
        $this->assertSame(14, Message::where('type', 'file')->count());

        // Rejected files explain why, in the page and to the drag-and-drop code
        $big = UploadedFile::fake()->create('big.pdf', 6000);
        $this->openChat()->set('attachment', $big)->assertSet('attachment', null)->assertSee('too big')
            ->set('body', 'just text')->call('sendMessage')->assertHasNoErrors()->assertDontSee('too big');
        $this->openChat()->set('attachment', $file('exe'))->assertSee('That file type');
        $this->openChat()->set('dropAttachment', $big)->call('sendDroppedFile', $this->chat->id)
            ->assertReturned(false)->assertDispatched('drop-send-error', message: 'That file is too big. Files can be up to 5 MB.');
        $this->openChat()->set('dropAttachment', $file('pdf'))->call('sendDroppedFile', $this->chat->id)->assertReturned(true);
        $this->openChat()->call('_uploadErrored', 'attachment', null, false)->assertSee('up to 5 MB');

        $this->openChat()->set('attachment', $file('exe'))->call('sendMessage')->assertHasErrors('attachment');
        $this->openChat()->set('dropAttachment', $file('exe'))->call('sendDroppedFile', $this->chat->id)->assertHasErrors('dropAttachment');
    }
}
