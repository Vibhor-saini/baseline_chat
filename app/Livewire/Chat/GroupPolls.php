<?php

namespace App\Livewire\Chat;

use App\Events\MessageSent;
use App\Events\PollUpdated;
use App\Helpers\AvatarColor;
use App\Models\Message;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * Polls in the open group. A poll is a message of type "poll" whose text is
 * the question; everyone in the group can vote and see who voted for what. In a secret poll
 * nobody sees the names, not even the person who made it.
 */
trait GroupPolls
{
    public bool   $showPollModal = false;
    public string $pollQuestion  = '';
    public array  $pollOptions   = ['', ''];
    public bool   $pollMultiple  = false;
    public bool   $pollSecret    = false;

    /** When voting stops: '' (never), a key of POLL_ENDS, or 'custom' with the time in $pollEndsAt. */
    public string $pollEnds      = '';
    public string $pollEndsAt    = '';

    public const POLL_ENDS = ['1h' => 'In 1 hour', '4h' => 'In 4 hours', '1d' => 'In 1 day', '7d' => 'In 1 week'];

    /** The poll whose votes are listed by name, or null. */
    public ?int $pollVotesFor = null;

    /* ── New poll popup ──────────────────────────────────────────────── */

    public function openPollModal(): void
    {
        $this->closePollWindows();
        if (! $this->selectedConversation?->is_group || $this->isSendingOff($this->selectedConversation)) return;
        $this->showPollModal = true;
    }

    public function closePollWindows(): void
    {
        $this->reset('showPollModal', 'pollQuestion', 'pollOptions', 'pollMultiple', 'pollSecret', 'pollEnds', 'pollEndsAt', 'pollVotesFor');
        $this->resetErrorBag(['pollQuestion', 'pollOptions', 'pollEndsAt']);
    }

    public function addPollOption(): void
    {
        if (count($this->pollOptions) < Message::POLL_MAX_OPTIONS) $this->pollOptions[] = '';
    }

    public function removePollOption(int $index): void
    {
        if (count($this->pollOptions) <= 2) return;
        unset($this->pollOptions[$index]);
        $this->pollOptions = array_values($this->pollOptions);
    }

    /** The end of the new poll, null for none, or false when the choice isn't valid. */
    private function pollEnd(): Carbon|false|null
    {
        if ($this->pollEnds === '') return null;
        if (isset(self::POLL_ENDS[$this->pollEnds])) {
            $count = (int) $this->pollEnds;
            return str_ends_with($this->pollEnds, 'h') ? now()->addHours($count) : now()->addDays($count);
        }
        if ($this->pollEnds !== 'custom') return false;

        $time = rescue(fn () => Carbon::createFromFormat('!Y-m-d\TH:i', $this->pollEndsAt), null, false);
        return $time && $time->format('Y-m-d\TH:i') === $this->pollEndsAt ? $time : false;
    }

    public function createPoll(): void
    {
        $group = $this->selectedConversation;
        if (! $group?->is_group) return;
        if ($this->isSendingOff($group)) {
            $this->closePollWindows();
            $this->dispatch('drop-send-error', message: 'Only admins can send messages in this group.');
            return;
        }

        $this->resetErrorBag(['pollQuestion', 'pollOptions', 'pollEndsAt']);
        $ends = $this->pollEnd();
        $this->pollQuestion = trim($this->pollQuestion);
        $options = collect($this->pollOptions)
            ->map(fn ($text) => is_string($text) ? trim(preg_replace('/\s+/u', ' ', $text) ?? '') : '')
            ->filter(fn ($text) => $text !== '')->values();

        $errors = array_filter([
            'pollQuestion' => match (true) {
                $this->pollQuestion === ''            => 'Write a question.',
                mb_strlen($this->pollQuestion) > 300  => 'Keep the question under 300 characters.',
                default                               => null,
            },
            'pollOptions' => match (true) {
                $options->count() < 2                                       => 'Write at least 2 answers.',
                $options->count() > Message::POLL_MAX_OPTIONS               => 'A poll can have up to ' . Message::POLL_MAX_OPTIONS . ' answers.',
                $options->contains(fn ($text) => mb_strlen($text) > 100)    => 'Keep each answer under 100 characters.',
                $options->unique(fn ($text) => mb_strtolower($text))->count() < $options->count() => 'Two answers are the same.',
                default                                                     => null,
            },
            'pollEndsAt' => match (true) {
                $ends === false                     => 'Choose a valid date and time.',
                $ends && $ends->isPast()            => 'Choose a time that is still to come.',
                $ends && $ends->gt(now()->addYear()) => 'A poll can stay open for up to a year.',
                default                             => null,
            },
        ]);
        if ($errors) throw ValidationException::withMessages($errors);

        $this->mustRender();

        $message = DB::transaction(function () use ($group, $options, $ends) {
            $message = Message::create([
                'conversation_id' => $group->id,
                'sender_id'       => auth()->id(),
                'type'            => 'poll',
                'body'            => $this->pollQuestion,
                'poll_multiple'   => $this->pollMultiple,
                'poll_ends_at'    => $ends,
                'poll_secret'     => $this->pollSecret,
            ]);
            DB::table('poll_options')->insert(
                $options->map(fn ($text) => ['message_id' => $message->id, 'text' => $text])->all()
            );
            return $message;
        });
        $message->load('sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview');

        $this->closePollWindows();
        $this->addOwnMessage($message);
        $group->update(['last_message_at' => now()]);
        $this->restoreForRecipient($group);
        MessageSent::announce($message);
        $this->loadConversations();
        $this->dispatch('message-sent');
    }

    /* ── Voting and results ──────────────────────────────────────────── */

    /** Vote for an answer, or take the vote back when it is already mine. */
    public function votePoll(int $messageId, int $optionId): void
    {
        if (! $this->selectedConversation?->is_group) return;

        $ended   = false;
        $changed = DB::transaction(function () use ($messageId, $optionId, &$ended) {
            // Locked, so two quick clicks can't leave two votes in a one-answer poll
            $poll = Message::where('conversation_id', $this->selectedConversationId)
                ->where('type', 'poll')->lockForUpdate()->find($messageId);
            $options = DB::table('poll_options')->where('message_id', $messageId)->pluck('id');
            if (! $poll || ! $options->contains($optionId)) return false;
            if ($ended = $poll->pollEnded()) return false;

            $mine   = DB::table('poll_votes')->where('user_id', auth()->id())->whereIn('option_id', $options);
            $hadIt  = (clone $mine)->where('option_id', $optionId)->exists();
            if ($hadIt) {
                $mine->where('option_id', $optionId)->delete();
                return true;
            }
            if (! $poll->poll_multiple) $mine->delete();
            DB::table('poll_votes')->insert(['option_id' => $optionId, 'user_id' => auth()->id(), 'created_at' => now()]);

            return true;
        });

        unset($this->polls);
        if ($ended) $this->dispatch('drop-send-error', message: 'This poll has ended.');
        if ($changed) broadcast(new PollUpdated($this->selectedConversationId, $messageId))->toOthers();
    }

    /** The person who made the poll stops the voting now. It cannot be opened again. */
    public function endPoll(int $messageId): void
    {
        if (! $this->selectedConversation?->is_group) return;

        $ended = Message::where('conversation_id', $this->selectedConversationId)
            ->where('type', 'poll')->where('sender_id', auth()->id())->whereKey($messageId)
            ->where(fn ($q) => $q->whereNull('poll_ends_at')->orWhere('poll_ends_at', '>', now()))
            ->update(['poll_ends_at' => now()]);

        unset($this->polls);
        if ($ended) broadcast(new PollUpdated($this->selectedConversationId, $messageId))->toOthers();
    }

    /** Called from JS when someone else voted, or when a poll on screen reached its end. */
    public function refreshPolls(): void
    {
        unset($this->polls);
    }

    public function showPollVotes(int $messageId): void
    {
        $this->pollVotesFor = isset($this->polls[$messageId]) && ! $this->polls[$messageId]['secret'] ? $messageId : null;
    }

    /**
     * Answers and votes of the polls on screen, as message id => [voters, options, end].
     */
    #[Computed]
    public function polls(): array
    {
        $ids = array_map(fn ($m) => $m->id, array_filter($this->messages, fn ($m) => $m->type === 'poll' && ! $m->deleted_at));
        if (! $ids) return [];

        // Read again: a poll can end after its message was loaded
        $polls   = Message::whereKey($ids)->get(['id', 'sender_id', 'poll_ends_at', 'poll_secret'])->keyBy('id');
        $options = DB::table('poll_options')->whereIn('message_id', $ids)->orderBy('id')->get();
        $votes   = DB::table('poll_votes')
            ->join('users', 'users.id', '=', 'poll_votes.user_id')
            ->whereIn('option_id', $options->pluck('id'))
            ->orderBy('poll_votes.created_at')->orderBy('users.name')
            ->get(['option_id', 'users.id', 'users.name', 'users.profile_image', 'poll_votes.created_at'])
            ->groupBy('option_id');

        return $options->groupBy('message_id')->map(function ($answers, $id) use ($votes, $polls) {
            $voters = $answers->flatMap(fn ($a) => $votes->get($a->id, collect())->pluck('id'))->unique()->count();

            $ends   = $polls->get($id)?->poll_ends_at;
            $secret = (bool) $polls->get($id)?->poll_secret;
            $ended  = (bool) $polls->get($id)?->pollEnded();

            return [
                'voters'  => $voters,
                'secret'  => $secret,
                'ended'   => $ended,
                'ends'    => $ends?->toISOString(),
                'when'    => $this->infoTime($ends),
                'canEnd'  => ! $ended && $polls->get($id)?->sender_id === auth()->id(),
                'options' => $answers->map(function ($answer) use ($votes, $voters, $secret) {
                    $people = $votes->get($answer->id, collect());
                    return [
                        'id'      => $answer->id,
                        'text'    => $answer->text,
                        'count'   => $people->count(),
                        'percent' => $voters ? (int) round($people->count() * 100 / $voters) : 0,
                        'mine'    => $people->contains('id', auth()->id()),
                        'people'  => $secret ? [] : $people->map(fn ($p) => [
                            'id'    => $p->id,
                            'name'  => $p->id === auth()->id() ? 'You' : $p->name,
                            'photo' => $p->profile_image ? Storage::url($p->profile_image) : null,
                            'color' => AvatarColor::gradient($p->id),
                            'time'  => $this->infoTime($p->created_at),
                        ])->all(),
                    ];
                })->all(),
            ];
        })->all();
    }
}
