<?php

namespace Tests\Feature;

use App\Events\AccountSuspended;
use App\Events\AnnouncementsChanged;
use App\Events\MessageDeleted;
use App\Events\ReportsChanged;
use App\Livewire\Admin\Activity;
use App\Livewire\Admin\Reports;
use App\Livewire\Admin\Users\Create;
use App\Livewire\Admin\Users\Edit;
use App\Livewire\Admin\Users\Import;
use App\Livewire\Admin\Users\Index as Users;
use App\Livewire\Chat\Index as Chat;
use App\Models\AdminActivity;
use App\Models\Announcement;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class AdminActivityTest extends TestCase
{
    use RefreshDatabase;

    private User $olive;
    private User $omar;
    private User $ravi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Event::fake([ReportsChanged::class, AccountSuspended::class, MessageDeleted::class, AnnouncementsChanged::class]);
        $this->olive = $this->user('Olive', true);
        $this->omar  = $this->user('Omar', true);
        $this->ravi  = $this->user('Ravi');
    }

    private function user(string $name, bool $admin = false): User
    {
        return User::factory()->create(['name' => $name, 'email' => strtolower($name) . '@example.test', 'account_status' => 'active', 'is_admin' => $admin])->fresh();
    }

    /** Every line so far, oldest first. */
    private function lines(): array
    {
        return AdminActivity::oldest('id')->get()->map->sentence()->all();
    }

    private function page(?User $admin = null)
    {
        return Livewire::actingAs($admin ?? $this->olive)->test(Activity::class);
    }

    public function test_adding_and_importing_users_is_recorded(): void
    {
        Livewire::actingAs($this->olive)->test(Create::class)
            ->set('name', 'Asha')->set('email', 'asha@example.test')->set('password', 'Secret-pass-123')->set('is_admin', true)
            ->call('save')->assertHasNoErrors();
        Livewire::actingAs($this->olive)->test(Import::class)
            ->set('file', UploadedFile::fake()->createWithContent('people.csv', "name,email,role\nआशा,a@example.test,member\nKabir,k@example.test,member\n"))
            ->call('import')->assertHasNoErrors();

        $this->assertSame(['Added Asha as an admin', 'Added 2 users from a CSV file'], $this->lines());
        $line = AdminActivity::first();
        $this->assertSame([$this->olive->id, 'Olive', '127.0.0.1'], [$line->admin_id, $line->admin_name, $line->ip_address]);
        $this->assertStringNotContainsString('Secret-pass-123', AdminActivity::all()->toJson());
        $this->page()->assertSee('asha@example.test')->assertSee('आशा, Kabir')
            ->set('search', 'आशा')->assertSee('from a CSV file')->assertDontSee('Added Asha');
    }

    public function test_a_failed_form_is_not_recorded(): void
    {
        Livewire::actingAs($this->olive)->test(Create::class)->set('name', 'A')->call('save')->assertHasErrors();
        Livewire::actingAs($this->olive)->test(Users::class)->call('delete', $this->olive->id)->call('toggleSuspended', $this->olive->id);
        Livewire::actingAs($this->olive)->test(Edit::class, ['user' => $this->olive])->set('is_admin', false)->call('update')->assertHasErrors();

        $this->assertSame([], $this->lines());
    }

    public function test_the_edit_form_records_only_what_changed(): void
    {
        $edit = fn () => Livewire::actingAs($this->olive)->test(Edit::class, ['user' => $this->ravi->fresh()]);

        $edit()->call('update')->assertHasNoErrors();
        $this->assertSame([], $this->lines());

        $edit()->set('name', 'Ravi Kumar')->set('is_admin', true)->set('account_status', 'suspended')->set('password', 'New-pass-12345')->call('update')->assertHasNoErrors();
        $this->assertSame(['Changed Ravi Kumar', 'Made Ravi Kumar an admin', 'Suspended Ravi Kumar', 'Set a new password for Ravi Kumar'], $this->lines());
        $this->assertSame(['Name: Ravi → Ravi Kumar'], AdminActivity::first()->notes());
        $this->assertStringNotContainsString('New-pass-12345', AdminActivity::all()->toJson());

        AdminActivity::query()->delete();
        $edit()->set('is_admin', false)->set('account_status', 'active')->call('update');
        $this->assertSame(['Removed the admin role from Ravi Kumar', 'Activated Ravi Kumar'], $this->lines());

        AdminActivity::query()->delete();
        Livewire::actingAs($this->olive)->test(Edit::class, ['user' => $this->olive->fresh()])->set('name', 'Olivia')->call('update');
        $this->assertSame(['Changed their own account'], $this->lines());
    }

    public function test_the_buttons_on_the_users_page_are_recorded_and_lines_outlive_people(): void
    {
        Livewire::actingAs($this->omar)->test(Users::class)
            ->call('toggleSuspended', $this->ravi->id)->call('toggleSuspended', $this->ravi->id)
            ->call('turnOffTwoFactor', $this->ravi->id)
            ->call('openResetModal', $this->ravi->id)->set('newPassword', 'abcd12345')->set('newPasswordConfirm', 'abcd12345')->call('confirmResetPassword')
            ->call('delete', $this->ravi->id);

        $all = ['Suspended Ravi', 'Activated Ravi', 'Turned off two-factor login for Ravi', 'Set a new password for Ravi', 'Deleted Ravi'];
        $this->assertSame($all, $this->lines());

        // Also after the admin who did it is gone
        Livewire::actingAs($this->olive)->test(Users::class)->call('delete', $this->omar->id);
        $this->assertSame([...$all, 'Deleted Omar'], $this->lines());
        $this->page()->assertSee('Deleted Ravi')->assertSee('ravi@example.test')->set('by', 'Omar')->assertSee('5 entries');
    }

    public function test_reports_are_recorded_without_the_text_and_hidden_from_the_admin_they_are_about(): void
    {
        $chat   = Conversation::create(['user_one_id' => $this->olive->id, 'user_two_id' => $this->ravi->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $report = function (User $sender) use ($chat) {
            $message = Message::create(['conversation_id' => $chat->id, 'sender_id' => $sender->id, 'body' => 'very rude words', 'type' => 'text']);
            return MessageReport::create(['message_id' => $message->id, 'reporter_id' => $this->omar->id, 'sender_id' => $sender->id, 'sender_name' => $sender->name,
                'reason' => 'abuse', 'message_text' => $message->body, 'message_type' => 'text', 'sent_at' => now()])->id;
        };

        $page = Livewire::actingAs($this->omar)->test(Reports::class);
        $page->call('decide', $report($this->ravi))->set('deleteMessage', true)->set('suspendSender', true)->call('close');
        $page->call('decide', $report($this->olive))->call('close');

        $this->assertSame(['Closed a report about a message from Ravi', 'Suspended Ravi', 'Closed a report about a message from Olive'], $this->lines());
        $this->assertStringNotContainsString('rude', AdminActivity::all()->toJson());
        $this->page($this->omar)->assertSee('from Olive')->assertSee('The message was deleted')->assertSee('The message stayed in the chat');
        $this->page($this->olive)->assertSee('from Ravi')->assertDontSee('from Olive')->assertSee('2 entries');
    }

    public function test_announcements_are_recorded(): void
    {
        Livewire::actingAs($this->olive)->test(Chat::class)->set('announcementBody', 'Office closed on Friday')->call('postAnnouncement');
        $id = Announcement::first()->id;
        Livewire::actingAs($this->ravi)->test(Chat::class)->call('deleteAnnouncement', $id);   // not an admin
        Livewire::actingAs($this->omar)->test(Chat::class)->call('deleteAnnouncement', $id);

        $this->assertSame(['Posted an announcement', 'Deleted an announcement by Olive'], $this->lines());
        $this->page()->assertSee('Office closed on Friday');
    }

    public function test_the_server_command_is_recorded_without_an_admin(): void
    {
        $this->artisan('two-factor:off', ['email' => 'ravi@example.test'])->assertSuccessful();

        $line = AdminActivity::first();
        $this->assertSame(['Server command', null, null], [$line->admin_name, $line->admin_id, $line->ip_address]);
    }

    public function test_only_admins_can_open_the_page(): void
    {
        $this->get('/activity')->assertRedirect();
        $this->actingAs($this->ravi)->get('/activity')->assertRedirect(route('chat.index'));
        Livewire::actingAs($this->ravi)->test(Activity::class)->assertForbidden();
        $this->actingAs($this->olive)->get('/activity')->assertOk()->assertSee('Nothing yet.');
        $this->actingAs($this->olive)->get('/dashboard')->assertSee(route('activity.index'));
    }

    public function test_filters_and_pages(): void
    {
        $this->travelTo('2026-12-01 10:00');
        $this->actingAs($this->omar);
        AdminActivity::record('user.suspended', $this->ravi);
        $this->travelTo('2026-12-28 10:00');
        $this->actingAs($this->olive);
        for ($i = 0; $i < 30; $i++) AdminActivity::record('password.reset', $this->omar);

        $page = $this->page()->assertSee('31 entries')->assertDontSee('Suspended Ravi')->call('gotoPage', 2)->assertSee('Suspended Ravi');
        // A filter goes back to the first page
        $page->set('type', 'security')->assertSee('30 entries')->assertSee('Set a new password for Omar');
        $page->set('type', 'suspensions')->assertSee('1 entry')->set('when', 'week')->assertSee('Nothing matches these filters.');
        $page->call('clear')->set('by', 'Omar')->assertSee('1 entry')->assertSee('Suspended Ravi');
        $page->call('clear')->set('search', 'rav')->assertSee('1 entry')->set('search', '%')->assertSee('Nothing matches');
        $page->call('clear')->set('type', 'nonsense')->set('when', 'x')->assertSee('31 entries');
    }

    public function test_every_action_has_a_sentence_and_is_in_a_filter(): void
    {
        $source = '';
        foreach (['app', 'routes'] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($folder), \FilesystemIterator::SKIP_DOTS)) as $file) $source .= file_get_contents($file);
        }
        preg_match_all("/(?:AdminActivity|static)::record\(([^;]+);/", $source, $calls);
        preg_match_all("/'((?:user|admin|tl|password|two-factor|report|announcement|backup|team)\.[a-z-]+)'/", implode($calls[1]), $used);
        $used    = array_unique($used[1]);
        $covered = array_merge(...array_column(AdminActivity::TYPES, 1));

        $this->assertEqualsCanonicalizing($covered, $used);
        foreach ($covered as $action) $this->assertNotSame($action, (new AdminActivity(['action' => $action]))->sentence());
    }
}
