<?php

namespace App\Livewire\Chat;

use App\Events\MessageSent;
use App\Events\PollUpdated;
use App\Helpers\AvatarColor;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * Polls in the open group. A poll is a message of type "poll" whose text is
 * the question; everyone in the group can vote and see who voted for what.
 */
trait GroupPolls
{
    public bool   $showPollModal = false;
    public string $pollQuestion  = '';
    public array  $pollOptions   = ['', ''];
    public bool   $pollMultiple  = false;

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
        $this->reset('showPollModal', 'pollQuestion', 'pollOptions', 'pollMultiple', 'pollVotesFor');
        $this->resetErrorBag(['pollQuestion', 'pollOptions']);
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

    public function createPoll(): void
    {
        $group = $this->selectedConversation;
        if (! $group?->is_group) return;
        if ($this->isSendingOff($group)) {
            $this->closePollWindows();
            $this->dispatch('drop-send-error', message: 'Only admins can send messages in this group.');
            return;
        }

        $this->resetErrorBag(['pollQuestion', 'pollOptions']);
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
        ]);
        if ($errors) throw ValidationException::withMessages($errors);

        $this->mustRender();

        $message = DB::transaction(function () use ($group, $options) {
            $message = Message::create([
                'conversation_id' => $group->id,
                'sender_id'       => auth()->id(),
                'type'            => 'poll',
                'body'            => $this->pollQuestion,
                'poll_multiple'   => $this->pollMultiple,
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

        $changed = DB::transaction(function () use ($messageId, $optionId) {
            // Locked, so two quick clicks can't leave two votes in a one-answer poll
            $poll = Message::where('conversation_id', $this->selectedConversationId)
                ->where('type', 'poll')->lockForUpdate()->find($messageId);
            $options = DB::table('poll_options')->where('message_id', $messageId)->pluck('id');
            if (! $poll || ! $options->contains($optionId)) return false;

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
        if ($changed) broadcast(new PollUpdated($this->selectedConversationId, $messageId))->toOthers();
    }

    /** Called from JS when someone else voted. */
    public function refreshPolls(): void
    {
        unset($this->polls);
    }

    public function showPollVotes(int $messageId): void
    {
        $this->pollVotesFor = isset($this->polls[$messageId]) ? $messageId : null;
    }

    /**
     * Answers and votes of the polls on screen, as message id => [voters, options].
     */
    #[Computed]
    public function polls(): array
    {
        $ids = array_map(fn ($m) => $m->id, array_filter($this->messages, fn ($m) => $m->type === 'poll' && ! $m->deleted_at));
        if (! $ids) return [];

        $options = DB::table('poll_options')->whereIn('message_id', $ids)->orderBy('id')->get();
        $votes   = DB::table('poll_votes')
            ->join('users', 'users.id', '=', 'poll_votes.user_id')
            ->whereIn('option_id', $options->pluck('id'))
            ->orderBy('poll_votes.created_at')->orderBy('users.name')
            ->get(['option_id', 'users.id', 'users.name', 'users.profile_image', 'poll_votes.created_at'])
            ->groupBy('option_id');

        return $options->groupBy('message_id')->map(function ($answers) use ($votes) {
            $voters = $answers->flatMap(fn ($a) => $votes->get($a->id, collect())->pluck('id'))->unique()->count();

            return [
                'voters'  => $voters,
                'options' => $answers->map(function ($answer) use ($votes, $voters) {
                    $people = $votes->get($answer->id, collect());
                    return [
                        'id'      => $answer->id,
                        'text'    => $answer->text,
                        'count'   => $people->count(),
                        'percent' => $voters ? (int) round($people->count() * 100 / $voters) : 0,
                        'mine'    => $people->contains('id', auth()->id()),
                        'people'  => $people->map(fn ($p) => [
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
