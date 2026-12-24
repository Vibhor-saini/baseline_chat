<?php

namespace Tests\Feature;

use App\Events\AccountSuspended;
use App\Events\MessageDeleted;
use App\Events\ReportsChanged;
use App\Livewire\Admin\ReportCount;
use App\Livewire\Admin\Reports;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class MessageReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $asha;
    private User $ravi;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('public');
        Storage::fake('local');
        Event::fake([ReportsChanged::class, AccountSuspended::class, MessageDeleted::class]);
        $this->admin = $this->user('Olive', true);
        $this->asha  = $this->user('Asha');
        $this->ravi  = $this->user('Ravi');
        $this->chat  = Conversation::create(['user_one_id' => $this->asha->id, 'user_two_id' => $this->ravi->id, 'status' => 'accepted', 'last_message_at' => now()]);
    }

    private function user(string $name, bool $admin = false): User
    {
        return User::factory()->create(['name' => $name, 'account_status' => 'active', 'is_admin' => $admin])->fresh();
    }

    private function message(User $from, string $body = 'You are useless', array $with = []): Message
    {
        return Message::create($with + ['conversation_id' => $this->chat->id, 'sender_id' => $from->id, 'body' => $body, 'type' => 'text']);
    }

    private function report(Message $message, ?User $by = null, string $reason = 'abuse', string $note = ''): MessageReport
    {
        Livewire::actingAs($by ?? $this->asha)->test(Chat::class)->call('openReport', $message->id)
            ->set('reportReason', $reason)->set('reportNote', $note)->call('sendReport')->assertHasNoErrors();

        return MessageReport::latest('id')->first();
    }

    private function page(?User $admin = null)
    {
        return Livewire::actingAs($admin ?? $this->admin)->test(Reports::class);
    }

    public function test_a_report_reaches_the_admin_with_only_that_message(): void
    {
        $this->message($this->ravi, 'Private other text');
        $message = $this->message($this->ravi);

        Livewire::actingAs($this->asha)->test(Chat::class)->call('selectConversation', $this->chat->id)
            ->call('openReport', $message->id)->assertSee('The sender is not told')
            ->set('reportReason', 'harassment')->set('reportNote', 'Third time')->call('sendReport')
            ->assertSet('reportMessageId', null)->assertDispatched('report-notice')->assertSee('Reported');

        Event::assertDispatched(ReportsChanged::class, function ($e) {
            return array_map(fn ($c) => $c->name, $e->broadcastOn()) === ['private-user.' . $this->admin->id] && array_keys($e->broadcastWith()) === ['newId'];
        });
        $this->page()->assertSee('You are useless')->assertSee('Harassment or threat')->assertSee('Third time')
            ->assertSee('reported by Asha')->assertDontSee('Private other text');
        Livewire::actingAs($this->admin)->test(ReportCount::class)->assertSee('1');
    }

    public function test_a_reason_is_needed_and_something_else_needs_words(): void
    {
        $page = Livewire::actingAs($this->asha)->test(Chat::class)->call('openReport', $this->message($this->ravi)->id);
        $page->call('sendReport')->assertHasErrors('reportReason');
        $page->set('reportReason', 'nonsense')->call('sendReport')->assertHasErrors('reportReason');
        $page->set('reportReason', 'other')->call('sendReport')->assertHasErrors('reportNote');
        $page->set('reportNote', str_repeat('x', 501))->call('sendReport')->assertHasErrors('reportNote');
        $this->assertSame(0, MessageReport::count());
    }

    public function test_own_messages_and_messages_of_other_chats_can_not_be_reported(): void
    {
        $page = Livewire::actingAs($this->asha)->test(Chat::class);
        $page->call('openReport', $this->message($this->asha)->id)->assertSet('reportMessageId', null);

        $outsider = $this->user('Meena');
        $message  = $this->message($this->ravi);
        Livewire::actingAs($outsider)->test(Chat::class)->call('openReport', $message->id)->assertSet('reportMessageId', null)
            ->set('reportMessageId', $message->id)->set('reportReason', 'spam')->call('sendReport');
        $this->assertSame(0, MessageReport::count());
    }

    public function test_one_report_per_person_and_one_card_per_message(): void
    {
        $this->chat->forceFill(['is_group' => true, 'name' => 'Office', 'user_one_id' => null, 'user_two_id' => null])->save();
        $meena = $this->user('Meena');
        $this->chat->members()->attach([$this->asha->id, $this->ravi->id, $meena->id]);
        $message = $this->message($this->ravi);

        $report = $this->report($message);
        Livewire::actingAs($this->asha)->test(Chat::class)->call('selectConversation', $this->chat->id)->call('openReport', $message->id)->assertSet('reportMessageId', null);
        $this->report($message, $meena, 'spam');

        $this->assertSame(1, MessageReport::waitingFor($this->admin->id));
        $page = $this->page()->assertSee('reported by Asha')->assertSee('reported by Meena');
        $this->assertCount(1, $page->viewData('cases'));

        $page->call('decide', $report->id)->set('deleteMessage', true)->call('close')->assertSee('No reports are waiting.');
        $this->assertSame(0, MessageReport::open()->count());
        $this->assertTrue($message->fresh()->trashed());
        $this->assertDatabaseHas('messages', ['conversation_id' => $this->chat->id, 'type' => 'system', 'body' => 'Olive (app admin) deleted a message from Ravi']);
        Event::assertDispatched(MessageDeleted::class);
        $page->call('showTab', 'closed')->assertSee('Message deleted, by Olive');
    }

    public function test_suspend_or_no_action(): void
    {
        $first = $this->report($this->message($this->ravi));
        $this->page()->call('decide', $first->id)->call('close')->call('showTab', 'closed')->assertSee('No action, by Olive');
        $this->assertFalse($this->ravi->fresh()->isSuspended());

        $second = $this->report($message = $this->message($this->ravi));
        $this->page()->call('decide', $second->id)->set('suspendSender', true)->call('close');
        $this->assertTrue($this->ravi->fresh()->isSuspended());
        $this->assertFalse($message->fresh()->trashed());
        Event::assertDispatched(AccountSuspended::class, 1);
    }

    public function test_the_reported_text_stays_when_the_sender_changes_or_deletes_it(): void
    {
        $message = $this->message($this->ravi);
        $this->report($message);

        $message->update(['body' => 'Have a nice day']);
        $this->page()->assertSee('You are useless')->assertSee('The sender changed it')->assertDontSee('Have a nice day');

        Livewire::actingAs($this->ravi)->test(Chat::class)->call('deleteMessage', $message->id);
        $this->page()->assertSee('You are useless')->assertSee('deleted from the chat');
    }

    public function test_a_reported_photo_is_kept_until_the_report_is_closed(): void
    {
        Storage::disk('public')->put('chat-files/a.png', 'photo');
        $message = $this->message($this->ravi, '', ['type' => 'image', 'file_path' => 'chat-files/a.png', 'file_name' => 'a.png']);
        $report  = $this->report($message);
        Livewire::actingAs($this->ravi)->test(Chat::class)->call('deleteMessage', $message->id);
        Storage::disk('public')->assertExists('chat-files/a.png');

        $url = route('reports.file', $report->id);
        $this->actingAs($this->asha)->get($url)->assertRedirect();
        $this->actingAs($this->admin)->get($url)->assertOk();

        $this->page()->call('decide', $report->id)->call('close');
        Storage::disk('public')->assertMissing('chat-files/a.png');
        $this->actingAs($this->admin)->get($url)->assertNotFound();
    }

    public function test_an_admin_does_not_judge_their_own_message(): void
    {
        $other = $this->user('Second', true);
        $this->ravi->forceFill(['is_admin' => true])->save();
        $report = $this->report($this->message($this->ravi));

        $this->page($this->ravi)->assertDontSee('You are useless')->call('decide', $report->id)->assertSet('decidingId', null);
        $this->assertSame(0, MessageReport::waitingFor($this->ravi->id));
        $this->page($other)->assertSee('You are useless');

        User::whereKey([$this->admin->id, $other->id])->update(['is_admin' => false]);
        Livewire::actingAs($this->asha)->test(Chat::class)->call('openReport', $this->message($this->ravi)->id)
            ->assertSet('reportMessageId', null)->assertDispatched('report-notice');
    }

    public function test_members_can_not_open_the_page(): void
    {
        $this->actingAs($this->asha)->get('/reports')->assertRedirect();
        Livewire::actingAs($this->asha)->test(Reports::class)->assertForbidden();
        $this->actingAs($this->admin)->get('/reports')->assertOk()->assertSee('No reports are waiting.');
    }

    public function test_deleting_the_accounts_keeps_the_report_readable(): void
    {
        $this->report($this->message($this->ravi));
        $this->chat->forceFill(['user_two_id' => null])->save();
        Message::query()->forceDelete();
        $this->ravi->delete();
        $this->asha->delete();

        $this->page()->assertSee('You are useless')->assertSee('deleted user')
            ->call('decide', MessageReport::sole()->id)->set('deleteMessage', true)->set('suspendSender', true)->call('close')
            ->call('showTab', 'closed')->assertSee('No action');
    }

    public function test_twenty_reports_an_hour(): void
    {
        for ($i = 0; $i < 20; $i++) $this->report($this->message($this->ravi, "m$i"));
        Livewire::actingAs($this->asha)->test(Chat::class)->call('openReport', $this->message($this->ravi)->id)
            ->set('reportReason', 'spam')->call('sendReport')->assertHasErrors('reportReason');
    }
}
