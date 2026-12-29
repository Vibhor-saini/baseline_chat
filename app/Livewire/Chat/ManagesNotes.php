<?php

namespace App\Livewire\Chat;

use App\Models\Conversation;
use App\Models\GroupNote;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Shared notes: one page for each group (teams have none), which everyone who can write in the
 * group can change. Every save is kept, so the history shows who changed what
 * and an older page can be brought back.
 */
trait ManagesNotes
{
    public bool   $noteEditing = false;
    public string $noteBody    = '';

    /** The group being written for, and the save the writing started from (0 = an empty page). */
    #[Locked] public ?int $noteGroupId = null;
    #[Locked] public int  $noteBase    = 0;

    /** Unsaved writing in groups I moved away from: group id => ['body' => …, 'base' => …]. */
    #[Locked] public array $noteDrafts = [];

    #[Locked] public bool $noteHistory = false;
    #[Locked] public ?int $noteShown   = null;   // the save opened in the history

    /** The open group's page, null when nothing was written yet. */
    #[Computed]
    public function note(): ?GroupNote
    {
        $group = $this->notesGroup();

        return $group ? GroupNote::latestIn($group->id) : null;
    }

    #[Computed]
    public function noteSaves(): array
    {
        $group = $this->notesGroup();
        if (! $group || ! $this->noteHistory) return [];

        return GroupNote::where('conversation_id', $group->id)->with('author:id,name')
            ->latest('id')->take(GroupNote::HISTORY)->get(['id', 'conversation_id', 'saved_by', 'created_at'])->all();
    }

    /** What the opened save changed: [['+' or '-', line], …]. */
    #[Computed]
    public function noteShownChanges(): array
    {
        $save = $this->saveInOpenGroup($this->noteShown);

        return $save ? GroupNote::changes($save->previous()?->body ?? '', $save->body) : [];
    }

    /** Somebody saved while I was writing: what they changed since I started. Null when nobody did. */
    #[Computed]
    public function noteConflict(): ?array
    {
        if (! $this->noteEditing || (int) $this->note?->id === $this->noteBase) return null;

        return GroupNote::changes($this->saveInOpenGroup($this->noteBase)?->body ?? '', $this->note->body);
    }

    /* ── Writing ─────────────────────────────────────────────────────── */

    public function editNote(): void
    {
        $group = $this->notesGroup();
        if (! $group || $this->noteEditing || $this->isSendingOff($group)) return;

        $this->closeNoteHistory();
        $this->noteGroupId = $group->id;
        $this->noteBody    = (string) $this->note?->body;
        $this->noteBase    = (int) $this->note?->id;
        $this->noteEditing = true;
    }

    public function stopNote(): void
    {
        $this->reset('noteEditing', 'noteBody', 'noteGroupId', 'noteBase');
        $this->resetErrorBag('noteBody');
        $this->forgetNote();
    }

    /** @param int $over the save this replaces, when I chose to save over somebody else's */
    public function saveNote(int $over = 0): void
    {
        $group = $this->notesGroup();
        if (! $group || ! $this->noteEditing || $this->noteGroupId !== $group->id) return;

        $this->resetErrorBag('noteBody');
        $body = $this->tidyNote($this->noteBody);
        if (mb_strlen($body) > GroupNote::MAX_LENGTH) {
            throw ValidationException::withMessages(['noteBody' => 'The notes are too long. They can have up to ' . number_format(GroupNote::MAX_LENGTH) . ' characters, these have ' . number_format(mb_strlen($body)) . '.']);
        }

        if (! $this->storeNote($group, $body, $over ?: $this->noteBase, $body === '' ? 'cleared the notes' : 'changed the notes')) return;
        $this->stopNote();
    }

    /** Bring back an older page. It becomes a new save, so nothing is lost. */
    public function restoreNote(int $saveId): void
    {
        $group = $this->notesGroup();
        $save  = $this->saveInOpenGroup($saveId);
        if (! $save || $this->noteEditing) return;

        if ($this->storeNote($group, $save->body, (int) $this->note?->id, 'brought back older notes')) $this->closeNoteHistory();
    }

    /* ── History ─────────────────────────────────────────────────────── */

    public function openNoteHistory(): void
    {
        $this->noteHistory = ! $this->noteEditing;
        $this->noteShown   = null;
        $this->forgetNote();
    }

    public function closeNoteHistory(): void
    {
        $this->reset('noteHistory', 'noteShown');
        $this->forgetNote();
    }

    public function showNoteSave(int $saveId): void
    {
        $this->noteShown = $this->noteShown === $saveId ? null : $saveId;
        $this->forgetNote();
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    /** Another chat is opened: keep what I was writing, and continue what I left there. */
    private function switchNotesTo(int $conversationId): void
    {
        if ($this->noteEditing) $this->noteDrafts[$this->noteGroupId] = ['body' => $this->noteBody, 'base' => $this->noteBase];
        $this->stopNote();
        $this->closeNoteHistory();

        $draft = $this->noteDrafts[$conversationId] ?? null;
        unset($this->noteDrafts[$conversationId]);
        if (! $draft) return;

        $this->noteEditing = true;
        $this->noteGroupId = $conversationId;
        ['body' => $this->noteBody, 'base' => $this->noteBase] = $draft;
    }

    /** False when I may not write here, or somebody else saved after $base. */
    private function storeNote(Conversation $group, string $body, int $base, string $what): bool
    {
        if ($this->isSendingOff($group->fresh())) {
            $this->dispatch('drop-send-error', message: 'Only group admins can change the notes now.');
            return false;
        }

        $me    = auth()->user();
        $quiet = false;
        $saved = DB::transaction(function () use ($group, $body, $base, $me, &$quiet) {
            Conversation::whereKey($group->id)->lockForUpdate()->first();   // two people saving at once: one after the other
            $last = GroupNote::latestIn($group->id);
            if ((int) $last?->id !== $base) return false;
            if ((string) $last?->body === $body) return $quiet = true;      // nothing changed

            GroupNote::create(['conversation_id' => $group->id, 'saved_by' => $me->id, 'body' => $body]);
            $oldest = GroupNote::where('conversation_id', $group->id)->latest('id')->skip(GroupNote::HISTORY)->value('id');
            if ($oldest) GroupNote::where('conversation_id', $group->id)->where('id', '<', $oldest)->delete();

            // Saving again and again while writing is one line in the chat, not ten
            $quiet = $last && $body !== '' && $last->body !== '' && $last->saved_by === $me->id && $last->created_at->gt(now()->subMinutes(10));

            return true;
        });

        $this->forgetNote();
        if (! $saved) return false;

        if (! $quiet) {
            $group->addSystemLine($me->name . ' ' . $what, $me->id);
            unset($this->groupActivity);
        }
        $this->refreshConversationData();
        $this->tellGroup($group);

        return true;
    }

    private function notesGroup(): ?Conversation
    {
        $group = $this->selectedConversation;

        return $group?->is_group && ! $group->is_team && $this->isParticipant($group->id) ? $group : null;
    }

    private function saveInOpenGroup(?int $saveId): ?GroupNote
    {
        $group = $saveId ? $this->notesGroup() : null;

        return $group ? GroupNote::where('conversation_id', $group->id)->find($saveId) : null;
    }

    private function tidyNote(string $text): string
    {
        $text = preg_replace('/[^\S\n]+$/mu', '', str_replace(["\r\n", "\r"], "\n", $text)) ?? $text;

        return trim($text, "\n");
    }

    private function forgetNote(): void
    {
        unset($this->note, $this->noteSaves, $this->noteShownChanges, $this->noteConflict);
    }
}
