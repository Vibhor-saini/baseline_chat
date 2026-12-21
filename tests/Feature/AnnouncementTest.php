<?php

namespace Tests\Feature;

use App\Events\AnnouncementsChanged;
use App\Livewire\Chat\Index as Chat;
use App\Models\Announcement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class AnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Event::fake([AnnouncementsChanged::class]);

        $this->admin = $this->makeUser('Boss', true);
        $this->user  = $this->makeUser('Worker', false);
    }

    private function makeUser(string $name, bool $admin): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => $admin, 'account_status' => 'active',
        ])->fresh();
    }

    public function test_an_admin_posts_and_everyone_sees_it_as_unread_until_opened(): void
    {
        Livewire::actingAs($this->admin)->test(Chat::class)
            ->call('openAnnouncements')
            ->set('announcementBody', "Office closed tomorrow.\nEnjoy the day!")
            ->call('postAnnouncement')
            ->assertHasNoErrors()
            ->assertSet('announcementBody', '')
            ->assertSee('Office closed tomorrow.')
            ->assertSet('unreadAnnouncements', 0); // own post is not "new" for the admin

        $this->assertSame(1, Announcement::count());
        Event::assertDispatched(AnnouncementsChanged::class, fn ($e) => $e->payload['action'] === 'posted'
            && $e->payload['author'] === 'Boss' && str_starts_with($e->payload['preview'], 'Office closed'));

        $page = Livewire::actingAs($this->user)->test(Chat::class)
            ->assertSet('unreadAnnouncements', 1)
            ->assertSeeHtml('class="announce-badge"');

        $page->call('openAnnouncements')
            ->assertSet('activeScreen', 'announcements')
            ->assertSet('unreadAnnouncements', 0)
            ->assertSeeHtml('Office closed tomorrow.<br />')
            ->assertDontSee('Post to everyone'); // users cannot post

        Livewire::actingAs($this->user)->test(Chat::class)->assertSet('unreadAnnouncements', 0);
    }

    public function test_only_admins_can_post_or_remove(): void
    {
        Livewire::actingAs($this->user)->test(Chat::class)
            ->set('announcementBody', 'I am not an admin')
            ->call('postAnnouncement');
        $this->assertSame(0, Announcement::count());

        $announcement = Announcement::create(['user_id' => $this->admin->id, 'body' => 'Real news']);

        Livewire::actingAs($this->user)->test(Chat::class)->call('deleteAnnouncement', $announcement->id);
        $this->assertSame(1, Announcement::count());

        Livewire::actingAs($this->admin)->test(Chat::class)->call('deleteAnnouncement', $announcement->id);
        $this->assertSame(0, Announcement::count());
        Event::assertDispatched(AnnouncementsChanged::class, fn ($e) => $e->payload['action'] === 'removed');
    }

    public function test_an_empty_announcement_is_refused_and_html_is_shown_as_text(): void
    {
        Livewire::actingAs($this->admin)->test(Chat::class)
            ->set('announcementBody', '   ')
            ->call('postAnnouncement')
            ->assertHasErrors('announcementBody');
        $this->assertSame(0, Announcement::count());

        Announcement::create(['user_id' => $this->admin->id, 'body' => '<script>alert(1)</script>']);
        Livewire::actingAs($this->user)->test(Chat::class)->call('openAnnouncements')
            ->assertDontSeeHtml('<script>alert(1)</script>')
            ->assertSee('<script>alert(1)</script>');
    }

    public function test_a_new_announcement_while_the_screen_is_open_is_read_at_once(): void
    {
        $page = Livewire::actingAs($this->user)->test(Chat::class)->call('openAnnouncements');

        Announcement::create(['user_id' => $this->admin->id, 'body' => 'Fresh news']);
        $page->call('refreshAnnouncements')->assertSet('unreadAnnouncements', 0)->assertSee('Fresh news');

        Announcement::create(['user_id' => $this->admin->id, 'body' => 'More news']);
        Livewire::actingAs($this->user)->test(Chat::class)->assertSet('unreadAnnouncements', 1);
    }

    public function test_suspended_users_cannot_listen_to_announcements(): void
    {
        $channels = Broadcast::getChannels();
        $check = $channels['announcements'];

        $this->assertTrue($check($this->user));
        $this->user->account_status = 'suspended';
        $this->assertFalse($check($this->user));
    }

    public function test_chat_list_unread_badges_survive_other_actions(): void
    {
        $chat = \App\Models\Conversation::create([
            'user_one_id' => $this->user->id, 'user_two_id' => $this->admin->id,
            'status' => 'accepted', 'last_message_at' => now(),
        ]);
        \App\Models\Message::create([
            'conversation_id' => $chat->id, 'sender_id' => $this->admin->id, 'body' => 'unread one', 'type' => 'text',
        ]);

        $page = Livewire::actingAs($this->user)->test(Chat::class)
            ->assertSeeHtml('id="unread-' . $chat->id . '"');

        // Each of these used to wipe every badge in the chat list
        foreach (['refreshAnnouncements', 'openAnnouncements', 'refreshPin', 'openSentRequests'] as $action) {
            $page->call($action)->assertSeeHtml('id="unread-' . $chat->id . '"');
        }
    }
}
