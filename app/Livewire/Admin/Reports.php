<?php

namespace App\Livewire\Admin;

use App\Events\ConversationUpdated;
use App\Events\ReportsChanged;
use App\Models\AdminActivity;
use App\Models\MessageReport;
use App\Models\User;
use Livewire\Attributes\On;
use Livewire\Component;

/** Messages that people reported, and what an admin decided. */
class Reports extends Component
{
    public string $tab = 'open';   // 'open' | 'closed'

    /** The report in the decision popup; it stands for every open report of its message. */
    public ?int $decidingId    = null;
    public bool $deleteMessage = false;
    public bool $suspendSender = false;

    /** Also checked here, not only on the address of the page. */
    public function boot(): void
    {
        abort_unless(auth()->user()?->is_admin, 403);
    }

    #[On('reports-changed')]
    public function refreshList(): void {}

    public function showTab(string $tab): void
    {
        $this->tab = $tab === 'closed' ? 'closed' : 'open';
    }

    public function decide(int $reportId): void
    {
        $this->cancel();
        $this->decidingId = MessageReport::open()->for(auth()->id())->find($reportId)?->id;
    }

    public function cancel(): void
    {
        $this->reset('decidingId', 'deleteMessage', 'suspendSender');
    }

    public function close(): void
    {
        $admin  = auth()->user();
        $report = MessageReport::open()->for($admin->id)->with('message.conversation', 'message.sender', 'sender')->find($this->decidingId);
        [$delete, $suspend] = [$this->deleteMessage, $this->suspendSender];
        $this->cancel();
        if (! $report) {
            session()->flash('error', 'Another admin has already closed this report.');
            return;
        }

        $message = $report->message;
        $sender  = $report->sender;
        $delete  = $delete && $message && ! $message->trashed();
        $suspend = $suspend && $sender && ! $sender->isSuspended();

        // Closed first: a reported file is kept only while a report is open
        MessageReport::open()
            ->when($message, fn ($q) => $q->where('message_id', $message->id), fn ($q) => $q->whereKey($report->id))
            ->update(['closed_at' => now(), 'closed_by' => $admin->id, 'message_deleted' => $delete, 'sender_suspended' => $suspend]);

        if ($delete) {
            $message->removeForEveryone($admin->id);
            $chat = $message->conversation;
            if ($chat?->is_group) {
                $chat->addSystemLine("{$admin->name} (app admin) deleted a message from {$report->sender_name}", $admin->id);
            }
            foreach ($chat?->recipientIds(0) ?? [] as $userId) broadcast(new ConversationUpdated($chat, $userId));
        } elseif ($message?->trashed()) {
            $message->deleteFileIfUnused();
        }
        AdminActivity::record('report.closed', $sender ?? new User(['name' => $report->sender_name]), [
            'message' => $delete ? 'deleted' : (! $message || $message->trashed() ? 'gone' : 'kept'),
        ]);
        if ($suspend) {
            $sender->suspend();
            AdminActivity::record('user.suspended', $sender);
        }

        broadcast(new ReportsChanged(MessageReport::judgesOf($report->sender_id ?? 0)))->toOthers();
        $this->dispatch('reports-changed');
        session()->flash('success', 'Report closed.');
    }

    public function render()
    {
        $reports = MessageReport::for(auth()->id())
            ->with('message', 'reporter:id,name', 'sender', 'closedBy:id,name')
            ->when($this->tab === 'open', fn ($q) => $q->open()->oldest('id'), fn ($q) => $q->whereNotNull('closed_at')->latest('closed_at')->latest('id'))
            ->take(200)->get();

        return view('livewire.admin.reports', [
            // One card per message, and per decision when it was reported again later
            'cases'    => $reports->groupBy(fn ($r) => ($r->message_id ?? "r{$r->id}") . '|' . $r->closed_at?->timestamp),
            'waiting'  => MessageReport::waitingFor(auth()->id()),
            'deciding' => $this->decidingId ? $reports->firstWhere('id', $this->decidingId) : null,
        ]);
    }
}
