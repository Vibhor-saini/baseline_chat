<?php

namespace Tests\Feature;

use App\Events\AccountSuspended;
use App\Livewire\Admin\Users\Index as AdminUsers;
use App\Livewire\Chat\Index as Chat;
use App\Livewire\Profile\Panel;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    private const EVIL = "Bob');alert(1);//";

    private User $me;
    private User $friend;
    private User $stranger;
    private Conversation $mine;
    private Conversation $private;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('public');

        $this->me       = $this->user('Me');
        $this->friend   = $this->user('Friend');
        $this->stranger = $this->user('Stranger');
        $this->mine     = $this->chat($this->me, $this->friend);
        $this->private  = $this->chat($this->friend, $this->stranger);
    }

    private function user(string $name, array $extra = []): User
    {
        return User::create($extra + [
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function chat(User $a, User $b): Conversation
    {
        return Conversation::create([
            'user_one_id' => $a->id, 'user_two_id' => $b->id,
            'status' => 'accepted', 'last_message_at' => now(),
        ]);
    }

    private function message(Conversation $c, User $from, array $extra = []): Message
    {
        return Message::create($extra + [
            'conversation_id' => $c->id, 'sender_id' => $from->id, 'body' => 'hello', 'type' => 'text',
        ]);
    }

    private function openChat()
    {
        return Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $this->mine->id);
    }

    // ── 1. Reading messages ──────────────────────────────────────────────

    public function test_append_message_ignores_messages_from_other_conversations(): void
    {
        $secret = $this->message($this->private, $this->friend, ['body' => 'TOP-SECRET']);

        $this->openChat()
            ->call('appendMessage', ['id' => $secret->id, 'conversation_id' => $this->mine->id])
            ->assertDontSee('TOP-SECRET');

        $this->assertNull($secret->fresh()->read_at);
    }

    public function test_append_message_still_works_for_the_open_conversation(): void
    {
        $page = $this->openChat();
        $new  = $this->message($this->mine, $this->friend, ['body' => 'live hello']);

        $page->call('appendMessage', ['id' => $new->id, 'conversation_id' => $this->mine->id])
            ->assertSee('live hello');

        $this->assertNotNull($new->fresh()->read_at);
    }

    public function test_open_conversation_id_cannot_be_changed_from_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->openChat()->set('selectedConversationId', $this->private->id);
    }

    // ── 2. Files and photos ──────────────────────────────────────────────

    public function test_files_and_photos_are_only_visible_to_participants(): void
    {
        foreach ([$this->private, $this->mine] as $chat) {
            $this->message($chat, $this->friend, ['type' => 'file', 'file_path' => 'chat-files/a.pdf', 'file_name' => 'a.pdf']);
            $this->message($chat, $this->friend, ['type' => 'image', 'file_path' => 'chat-files/b.png', 'file_name' => 'b.png']);
        }

        $page = $this->openChat();
        $this->assertCount(1, $page->get('conversationFiles'));
        $this->assertCount(1, $page->get('conversationPhotos'));

        $page->call('loadConversationFiles', $this->private->id)->assertSet('conversationFiles', []);
        $page->call('loadConversationPhotos', $this->private->id)->assertSet('conversationPhotos', []);
    }

    // ── 3. Forward preview ───────────────────────────────────────────────

    public function test_forward_modal_rejects_messages_from_other_conversations(): void
    {
        $secret = $this->message($this->private, $this->friend, ['body' => 'TOP-SECRET']);

        $this->openChat()->call('openForwardModal', $secret->id)->assertForbidden();
    }

    public function test_forward_modal_still_previews_own_messages(): void
    {
        $msg = $this->message($this->mine, $this->friend, ['body' => 'share me']);

        $this->openChat()->call('openForwardModal', $msg->id)
            ->assertSet('showForwardModal', true)
            ->assertSet('forwardingMessagePreview.body', 'share me');
    }

    // ── 4. Replies ───────────────────────────────────────────────────────

    public function test_reply_cannot_quote_a_message_from_another_conversation(): void
    {
        $secret = $this->message($this->private, $this->friend, ['body' => 'TOP-SECRET']);

        $this->openChat()
            ->set('replyingToMessageId', $secret->id)
            ->set('body', 'my reply')
            ->call('sendMessage')
            ->assertDontSee('TOP-SECRET');

        $this->assertNull(Message::where('body', 'my reply')->sole()->reply_to_id);
    }

    public function test_normal_reply_is_still_saved(): void
    {
        $msg = $this->message($this->mine, $this->friend);

        $this->openChat()->call('setReply', $msg->id)->set('body', 'my reply')->call('sendMessage');

        $this->assertSame($msg->id, Message::where('body', 'my reply')->sole()->reply_to_id);
    }

    // ── 5. Script injection ──────────────────────────────────────────────

    public function test_names_cannot_break_out_of_inline_handlers(): void
    {
        $this->friend->update(['name' => self::EVIL]);
        $this->message($this->mine, $this->friend, ['type' => 'file', 'file_path' => 'chat-files/a.pdf', 'file_name' => "x');alert(2);//.pdf"]);
        $this->message($this->mine, $this->friend, ['type' => 'image', 'file_path' => 'chat-files/b.png', 'file_name' => 'b.png']);

        $page = $this->openChat();

        foreach (['chat', 'files', 'photos'] as $tab) {
            $handlers = $this->handlers($page->call('setActiveTab', $tab)->html());
            $expected = ['chat' => '_confirmDeleteConversation', 'files' => '_openPdfViewer', 'photos' => '_openPhotoLightbox'][$tab];

            $this->assertStringContainsString($expected, implode("\n", $handlers));
            foreach ($handlers as $js) {
                $this->assertDoesNotMatchRegularExpression("/'\\);alert\\(/", $js);
            }
        }
    }

    /** All onclick values, decoded the way a browser would before running them. */
    private function handlers(string $html): array
    {
        preg_match_all('/onclick="([^"]*)"/', $html, $m);

        return array_map(fn ($v) => html_entity_decode($v, ENT_QUOTES | ENT_HTML5), $m[1]);
    }

    // ── 6. Suspended users ────────────────────────────────────

    /** Posts a real Livewire request, as an already-open chat page would. */
    private function sendFromOpenPage(array $blocked)
    {
        $html = $this->actingAs($this->me)->get('/chat?conversation=' . $this->mine->id)->assertOk()->getContent();

        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m);
        $snapshot = collect($m[1])->map(fn ($s) => html_entity_decode($s, ENT_QUOTES))
            ->first(fn ($s) => array_key_exists('draftBodies', json_decode($s, true)['data']));
        $this->assertNotNull($snapshot);

        $this->me->update($blocked + ['name' => 'Me']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->me->fresh());

        return $this->withHeaders(['X-Livewire' => 'true'])->postJson(Livewire::getUpdateUri(), [
            '_token' => csrf_token(),
            'components' => [[
                'snapshot' => $snapshot,
                'updates'  => ['body' => 'from open page'],
                'calls'    => [['path' => '', 'method' => 'sendMessage', 'params' => []]],
            ]],
        ]);
    }

    public function test_active_user_can_send_from_an_open_page(): void
    {
        $this->sendFromOpenPage([])->assertOk();
        $this->assertDatabaseHas('messages', ['body' => 'from open page']);
    }

    public function test_suspended_user_cannot_send_from_an_open_page(): void
    {
        $this->sendFromOpenPage(['account_status' => 'suspended'])->assertRedirect(route('account.suspended'));
        $this->assertDatabaseMissing('messages', ['body' => 'from open page']);
        $this->assertGuest();
    }

    public function test_live_channel_login_checks_the_account_is_active(): void
    {
        $this->actingAs($this->me)->post('/broadcasting/auth', ['channel_name' => 'private-user.' . $this->me->id])->assertOk();

        $this->me->update(['account_status' => 'suspended']);
        $this->actingAs($this->me->fresh())->post('/broadcasting/auth', ['channel_name' => 'private-user.' . $this->me->id])
            ->assertRedirect(route('account.suspended'));
    }

    public function test_admin_can_suspend_a_user_and_activate_them_again(): void
    {
        Event::fake([AccountSuspended::class]);
        $admin = $this->user('Admin', ['is_admin' => true]);
        $page  = Livewire::actingAs($admin)->test(AdminUsers::class);

        $page->call('openConfirm', 'toggle', $this->me->id, 'suspend')->assertSee('Suspend Account?')
            ->call('executeConfirm')->assertSee('Suspended')->assertSee('Activate account');
        Event::assertDispatched(AccountSuspended::class, fn ($e) => $e->userId === $this->me->id);
        $this->actingAs($this->me->fresh())->get('/chat')->assertRedirect(route('account.suspended'));
        $this->get('/account-suspended')->assertOk()->assertSee('Account Suspended');

        $this->actingAs($admin);
        $page->call('openConfirm', 'toggle', $this->me->id, 'activate')->assertSee('Activate Account?')
            ->call('executeConfirm');
        Event::assertDispatchedTimes(AccountSuspended::class, 1); // no kick when activating
        $this->app['auth']->forgetGuards();
        $this->post('/login', ['email' => $this->me->email, 'password' => 'password'])->assertRedirect('/chat');
        $this->get('/chat')->assertOk();

        $this->actingAs($admin);
        $page->call('toggleSuspended', $admin->id);
        $this->assertFalse($admin->fresh()->isSuspended());
    }

    public function test_previously_disabled_accounts_become_suspended(): void
    {
        $migration = require database_path('migrations/2026_12_14_120000_merge_disabled_into_suspended_on_users_table.php');
        $migration->down();
        \Illuminate\Support\Facades\DB::table('users')->where('id', $this->me->id)->update(['is_active' => false]);

        $migration->up();

        $this->assertTrue($this->me->fresh()->isSuspended());
        $this->assertFalse($this->friend->fresh()->isSuspended());
    }

    // ── Password changes and removed admins ──────────────────────────────

    /** Logs in through the real login form and returns that browser's cookies. */
    private function logInAsNewBrowser(bool $remember = false): array
    {
        $this->useBrowser([]);
        $response = $this->post('/login', [
            'email' => $this->me->email, 'password' => 'password', 'remember' => $remember,
        ])->assertRedirect();

        return collect($response->headers->getCookies())
            ->filter(fn ($c) => $c->getValue())
            ->mapWithKeys(fn ($c) => [$c->getName() => $c->getValue()])->all();
    }

    private function useBrowser(array $cookies): void
    {
        $this->app['session']->driver()->flush();
        $this->app->forgetInstance('session');
        $this->app->forgetInstance('session.store');
        $this->app->forgetInstance(\Illuminate\Session\Middleware\StartSession::class);
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        $this->app['auth']->forgetGuards();
        $this->unencryptedCookies = $cookies;
        $this->withCredentials = true; // send cookies with JSON requests too
        $this->defaultCookies = [];
    }

    /** Uses the real profile panel on the chat page, as the current browser. */
    private function changePasswordInProfilePanel(string $current, string $new): void
    {
        preg_match_all('/wire:snapshot="([^"]*)"/', $this->get('/chat')->assertOk()->getContent(), $m);
        $snapshot = collect($m[1])->map(fn ($s) => html_entity_decode($s, ENT_QUOTES))
            ->first(fn ($s) => array_key_exists('newPasswordField', json_decode($s, true)['data']));

        $this->withHeaders(['X-Livewire' => 'true'])->postJson(Livewire::getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates'  => ['currentPassword' => $current, 'newPasswordField' => $new, 'confirmPasswordField' => $new],
            'calls'    => [['path' => '', 'method' => 'changePassword', 'params' => []]],
        ]]])->assertOk();
        $this->flushHeaders();
    }

    public function test_changing_password_logs_out_other_sessions_only(): void
    {
        config(['session.driver' => 'file', 'session.files' => $dir = sys_get_temp_dir() . '/chat-sessions-' . uniqid()]);
        mkdir($dir);

        try {
            $mine       = $this->logInAsNewBrowser();
            $other      = $this->logInAsNewBrowser();
            $remembered = $this->logInAsNewBrowser(remember: true);

            foreach ([$mine, $other, $remembered] as $browser) {
                $this->useBrowser($browser);
                $this->postJson('/presence/ping')->assertOk();
            }

            $this->useBrowser($mine);
            $this->changePasswordInProfilePanel('password', 'new-password');
            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('new-password', $this->me->fresh()->password));

            $this->useBrowser($other);
            $this->postJson('/presence/ping')->assertUnauthorized();
            $this->useBrowser($other);
            $this->get('/chat')->assertRedirect(route('login'));

            // A "remember me" cookie must not get the old session back in either
            $this->useBrowser(array_filter($remembered, fn ($k) => str_starts_with($k, 'remember_'), ARRAY_FILTER_USE_KEY));
            $this->postJson('/presence/ping')->assertUnauthorized();

            $this->useBrowser($mine);
            $this->postJson('/presence/ping')->assertOk();
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }
    }

    /** Clicks "Disable" on an admin page opened before the admin's role was set to $isAdmin. */
    private function disableFromOpenAdminPage(bool $isAdmin)
    {
        $admin = $this->user('Admin', ['is_admin' => true]);
        $html  = $this->actingAs($admin)->get('/users')->assertOk()->getContent();

        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $m);
        $snapshot = collect($m[1])->map(fn ($s) => html_entity_decode($s, ENT_QUOTES))
            ->first(fn ($s) => array_key_exists('resetUserId', json_decode($s, true)['data']));

        $admin->update(['is_admin' => $isAdmin]);
        $this->app['auth']->forgetGuards();

        return $this->actingAs($admin->fresh())->withHeaders(['X-Livewire' => 'true'])
            ->postJson(Livewire::getUpdateUri(), ['_token' => csrf_token(), 'components' => [[
                'snapshot' => $snapshot, 'updates' => [],
                'calls' => [['path' => '', 'method' => 'toggleSuspended', 'params' => [$this->me->id]]],
            ]]]);
    }

    /**
     * chat.js pings the server (and leaves for /login on a 401) only when <body>
     * carries the user's ID. If a signed-out page had it, that page would reload forever.
     */
    public function test_only_signed_in_pages_tell_chat_js_to_ping(): void
    {
        foreach (['/', '/login', '/forgot-password', '/reset-password/x', '/account-suspended'] as $url) {
            $this->assertDoesNotMatchRegularExpression('/<body[^>]*data-user-id/', $this->get($url)->assertOk()->getContent(), $url);
        }

        $this->assertMatchesRegularExpression(
            '/<body[^>]*data-user-id="' . $this->me->id . '"/',
            $this->actingAs($this->me)->get('/chat')->assertOk()->getContent()
        );
    }

    public function test_admin_can_use_an_open_admin_page(): void
    {
        $this->disableFromOpenAdminPage(isAdmin: true)->assertOk();
        $this->assertTrue($this->me->fresh()->isSuspended());
    }

    public function test_removed_admin_cannot_use_an_open_admin_page(): void
    {
        $this->disableFromOpenAdminPage(isAdmin: false)->assertRedirect(route('chat.index'));
        $this->assertFalse($this->me->fresh()->isSuspended());
    }

    // ── 7. Avatars ───────────────────────────────────────────────────────

    public function test_user_cannot_claim_someone_elses_avatar_file(): void
    {
        Storage::disk('public')->put('profile-images/friend.jpg', 'x');
        $this->friend->update(['profile_image' => 'profile-images/friend.jpg']);

        Livewire::actingAs($this->me)->test(Panel::class)
            ->call('setAvatarPath', 'profile-images/friend.jpg')
            ->assertSet('avatarPath', '')
            ->set('avatarPath', 'profile-images/friend.jpg')
            ->call('save')
            ->call('removeAvatar');

        $this->assertNull($this->me->fresh()->profile_image);
        Storage::disk('public')->assertExists('profile-images/friend.jpg');
    }

    public function test_user_can_still_change_their_own_avatar(): void
    {
        Storage::disk('public')->put('profile-images/old.jpg', 'x');
        $this->me->update(['profile_image' => 'profile-images/old.jpg']);

        $png  = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $path = $this->actingAs($this->me)
            ->post('/profile/avatar', ['avatar' => UploadedFile::fake()->createWithContent('me.png', $png)])
            ->assertOk()->json('path');

        Livewire::actingAs($this->me)->test(Panel::class)->call('setAvatarPath', $path)->call('save');

        $this->assertSame($path, $this->me->fresh()->profile_image);
        Storage::disk('public')->assertExists($path);
        Storage::disk('public')->assertMissing('profile-images/old.jpg');
    }
}
