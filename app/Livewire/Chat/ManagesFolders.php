<?php

namespace App\Livewire\Chat;

use App\Models\ChatFolder;
use App\Models\Conversation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Folders for the chat list. They belong to one person and nobody else sees them.
 * A chat can be in several folders, and it stays in the normal list too. An open
 * folder shows its chats, groups and teams together.
 */
trait ManagesFolders
{
    /** The folder that is open in the list; null = all chats. */
    #[Locked] public ?int $openFolder = null;

    /** chat id => ids of its folders, and folder id => how many of its chats have something new. */
    #[Locked] public array $folderOf  = [];
    #[Locked] public array $folderNew = [];

    public bool   $showFolderModal = false;
    #[Locked] public ?int $folderId = null;   // the folder being changed; null = a new one
    public string $folderName   = '';
    public string $folderSearch = '';
    public array  $folderChats  = [];         // ids of the ticked chats

    #[Computed]
    public function folders(): array
    {
        return $this->myFolders()->orderBy('id')->get()->all();
    }

    public function showFolder(int $folderId): void
    {
        $this->openFolder         = $folderId && $this->myFolders()->whereKey($folderId)->exists() ? $folderId : null;
        $this->conversationSearch = '';
        $this->loadConversations();
    }

    public function addToFolder(int $conversationId, int $folderId): void
    {
        if (! $this->isParticipant($conversationId)) return;

        $this->myFolders()->find($folderId)?->chats()->syncWithoutDetaching([$conversationId]);
        $this->loadConversations();
        $this->dispatch('close-conv-menu', conversationId: $conversationId);
    }

    public function takeOutOfFolder(int $conversationId, int $folderId): void
    {
        $this->myFolders()->find($folderId)?->chats()->detach($conversationId);
        $this->loadConversations();
        $this->dispatch('close-conv-menu', conversationId: $conversationId);
    }

    /* ── New folder and Change folder ────────────────────────────────── */

    /** @param int $withChat a chat to start with, from "New folder" in its menu */
    public function newFolder(int $withChat = 0): void
    {
        $this->closeFolderModal();
        if (count($this->folders) >= ChatFolder::MAX_EACH) {
            $this->dispatch('drop-send-error', message: 'You can have up to ' . ChatFolder::MAX_EACH . ' folders.');
            return;
        }

        if ($withChat) {
            $this->folderChats = [(string) $withChat];
            $this->dispatch('close-conv-menu', conversationId: $withChat);
        }
        $this->showFolderModal = true;
    }

    public function editFolder(int $folderId): void
    {
        $this->closeFolderModal();
        $folder = $this->myFolders()->find($folderId);
        if (! $folder) return;

        $this->folderId        = $folder->id;
        $this->folderName      = $folder->name;
        $this->folderChats     = $folder->chats()->whereKey(array_column($this->folderChoices, 'id'))->pluck('conversations.id')->map(fn ($id) => (string) $id)->all();
        $this->showFolderModal = true;
    }

    public function closeFolderModal(): void
    {
        $this->reset('showFolderModal', 'folderId', 'folderName', 'folderSearch', 'folderChats');
        $this->resetErrorBag('folderName');
    }

    /** Every chat, group and team that can go in a folder. */
    #[Computed]
    public function folderChoices(): array
    {
        $me = auth()->id();

        return Conversation::accepted()->withParticipant($me)
            ->where(fn ($q) => $q->where('is_team', true)->orWhereNotExists(fn ($gone) => $gone->selectRaw('1')->from('conversation_user')
                ->whereColumn('conversation_user.conversation_id', 'conversations.id')
                ->where('conversation_user.user_id', $me)->where('is_deleted', true)))
            ->with(['userOne', 'userTwo'])->latest('last_message_at')->get()->all();
    }

    public function saveFolder(): void
    {
        $this->resetErrorBag('folderName');
        $name  = trim(preg_replace('/\s+/u', ' ', $this->folderName) ?? '');
        $error = match (true) {
            $name === ''                             => 'Give the folder a name.',
            mb_strlen($name) > ChatFolder::MAX_NAME  => 'The name can have up to ' . ChatFolder::MAX_NAME . ' letters.',
            $this->hasFolderNamed($name)             => 'You already have a folder with this name.',
            default                                  => null,
        };
        if ($error) throw ValidationException::withMessages(['folderName' => $error]);

        $folder = $this->folderId ? $this->myFolders()->find($this->folderId) : new ChatFolder(['user_id' => auth()->id()]);
        if (! $folder || (! $folder->exists && count($this->folders) >= ChatFolder::MAX_EACH)) {   // changed in another tab
            $this->closeFolderModal();
            $this->loadConversations();
            return;
        }

        $picked = array_values(array_intersect(array_map('intval', $this->folderChats), array_column($this->folderChoices, 'id')));
        DB::transaction(function () use ($folder, $name, $picked) {
            $folder->fill(['name' => $name])->save();
            $folder->chats()->sync($picked);
        });

        $this->closeFolderModal();
        unset($this->folders);
        $this->showFolder($folder->id);
    }

    /** The chats stay; they are only not in a folder any more. */
    public function deleteFolder(): void
    {
        if ($this->folderId) $this->myFolders()->whereKey($this->folderId)->delete();

        $this->closeFolderModal();
        unset($this->folders);
        $this->loadConversations();
    }

    /* ── Helpers ─────────────────────────────────────────────────────── */

    private function myFolders()
    {
        return ChatFolder::where('user_id', auth()->id());
    }

    private function hasFolderNamed(string $name): bool
    {
        foreach ($this->folders as $folder) {
            if ($folder->id !== $this->folderId && mb_strtolower($folder->name) === mb_strtolower($name)) return true;
        }

        return false;
    }
}
