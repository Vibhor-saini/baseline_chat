<?php

namespace App\Livewire\Chat;

use App\Events\ReportsChanged;
use App\Models\MessageReport;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/** Reporting somebody's message to the admins. The sender is not told. */
trait ReportsMessages
{
    public ?int   $reportMessageId = null;   // the message in the popup
    public string $reportReason    = '';
    public string $reportNote      = '';

    public function openReport(int $messageId): void
    {
        $this->closeReport();
        $message = $this->visibleMessage($messageId);
        if (! $message || $message->sender_id === auth()->id() || in_array($messageId, $this->reportedInChat)) return;

        if (! MessageReport::judgesOf($message->sender_id)) {
            $this->dispatch('report-notice', title: 'Can\'t report this', message: 'The sender is the only admin, so nobody else could check it.');
            return;
        }
        $this->reportMessageId = $messageId;
    }

    public function closeReport(): void
    {
        $this->reset('reportMessageId', 'reportReason', 'reportNote');
        $this->resetErrorBag(['reportReason', 'reportNote']);
    }

    public function sendReport(): void
    {
        $me      = auth()->id();
        $message = $this->reportMessageId ? $this->visibleMessage($this->reportMessageId) : null;
        $admins  = $message ? MessageReport::judgesOf($message->sender_id) : [];
        if (! $message || $message->sender_id === $me || ! $admins) {
            $this->closeReport();
            $this->dispatch('report-notice', title: 'Not reported', message: 'This message is no longer there.');
            return;
        }

        $this->resetErrorBag(['reportReason', 'reportNote']);
        $note   = trim($this->reportNote);
        $errors = array_filter([
            'reportReason' => isset(MessageReport::REASONS[$this->reportReason]) ? null : 'Choose a reason.',
            'reportNote'   => match (true) {
                mb_strlen($note) > 500                             => 'Keep it under 500 characters.',
                $this->reportReason === 'other' && $note === ''    => 'Write what is wrong.',
                default                                            => null,
            },
        ]);
        if (! $errors && ! RateLimiter::attempt("report:$me", 20, fn () => true, 3600)) {
            $errors['reportReason'] = 'You reported many messages. Please try again later.';
        }
        if ($errors) throw ValidationException::withMessages($errors);

        $report = MessageReport::firstOrCreate(['message_id' => $message->id, 'reporter_id' => $me], [
            'sender_id'    => $message->sender_id,
            'reason'       => $this->reportReason,
            'note'         => $note ?: null,
            'sender_name'  => $message->sender?->name ?? 'Unknown',
            'message_type' => $message->type,
            'message_text' => $message->body ?: ($message->type === 'file' ? $message->fileName() : null),
            'sent_at'      => $message->created_at,
        ]);

        $this->closeReport();
        unset($this->reportedInChat);
        if ($report->wasRecentlyCreated) broadcast(new ReportsChanged($admins, $report->id));
        $this->dispatch('reports-changed');   // the count of an admin who reports
        $this->dispatch('report-notice', title: 'Message reported', message: 'An admin will check it. The sender is not told who reported it.');
    }

    /** Ids of the messages in the open chat that I reported. */
    #[Computed]
    public function reportedInChat(): array
    {
        if (! $this->selectedConversationId) return [];

        return MessageReport::where('reporter_id', auth()->id())
            ->whereIn('message_id', fn ($q) => $q->select('id')->from('messages')->where('conversation_id', $this->selectedConversationId))
            ->pluck('message_id')->all();
    }
}
