<?php

namespace App\Livewire\Chat;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Validator;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use App\Models\ThreadReply;
use App\Models\User;
use App\Models\Message;
use App\Models\MessageReceipt;
use App\Models\Conversation;
use App\Models\MessageReaction;
use App\Events\MessageSent;
use App\Events\MessageDelivered;
use App\Events\MessageRead;
use App\Events\MessageEdited;
use App\Events\MessageReactionUpdated;
use App\Events\ConversationUpdated;
use App\Events\UserTyping;
use App\Events\MessagePinned;
use App\Services\LinkPreviewFetcher;
use App\Services\RichText;
use App\Events\AnnouncementsChanged;
use App\Models\AdminActivity;
use App\Models\Announcement;
use App\Models\ChatFolder;

class Index extends Component
{
    use WithFileUploads, ManagesRequests, ManagesFolders, ManagesGroup, JoinsGroups, GroupPolls, ManagesTasks, ManagesNotes, ManagesTods, ManagesThreads, PicksShared, ReportsMessages, SearchesMessages, ShowsSides;

    /** File types people can send, for both the attach button and drag-and-drop. */
    public const ATTACHMENT_RULES = [
        'required',
        'file',
        'max:5120', // 5 MB
        'mimes:jpg,jpeg,png,webp,gif,pdf,doc,docx,xls,xlsx,ppt,pptx,txt,zip,rar',
    ];

    /** Shown to the user when a file is rejected. */
    /** A recorded voice message: what browsers record (WebM/Ogg, or MP4 on Safari), up to 5 MB. */
    public const VOICE_RULES = [
        'required',
        'file',
        'max:5120',
        'mimetypes:audio/webm,audio/ogg,audio/mp4,audio/x-m4a,audio/aac,audio/mpeg,audio/wav,audio/x-wav,video/webm,video/mp4,application/ogg',
    ];
    public const VOICE_MAX_SECONDS = 300;   // 5 minutes

    /** The file ending for a recording of this type. */
    public static function voiceExtension(string $mime): string
    {
        return match (true) {
            str_contains($mime, 'webm') => 'webm',
            str_contains($mime, 'ogg')  => 'ogg',
            str_contains($mime, 'mp4'), str_contains($mime, 'm4a'), str_contains($mime, 'aac') => 'm4a',
            str_contains($mime, 'mpeg') => 'mp3',
            default                     => 'wav',
        };
    }

    /** How many files can wait in the message box to be sent together. */
    public const MAX_ATTACHMENTS = 10;

    private const ATTACHMENT_MESSAGES = [
        'max'   => 'That file is too big. Files can be up to 5 MB.',
        'mimes' => 'That file type can\'t be sent. You can send images, PDF, Word, Excel, PowerPoint, TXT, ZIP and RAR files.',
    ];

    /*
    |--------------------------------------------------------------------------
    | PUBLIC STATE
    |--------------------------------------------------------------------------
    | ALL collection-type properties are stored as plain arrays (not Eloquent
    | Collections). Livewire's validate() calls array_merge() on every public
    | property — if any property is a Collection, it throws:
    |   "array_merge(): Argument #1 must be of type array, Collection given"
    |
    | Fix: always end ->get()->all() or ->values()->all() so Livewire only
    | ever sees plain PHP arrays here.
    |--------------------------------------------------------------------------
    */

    public array $conversations   = [];
    public array $favorites       = [];
    public array $favoriteConvIds = [];  // plain int[] — survives Livewire dehydration
    public array $mutedConvIds    = [];  // chats this user has muted (plain int[])
    public array $archived        = [];  // chats this user moved into "Archived"
    public array $archivedConvIds = [];  // plain int[] of those chats
    /**
     * Unread count per chat (conversation id => count). Kept apart from the
     * conversation models because a "withCount" value is lost when Livewire
     * rebuilds the models on the next request, which hid every badge.
     */
    public array $unreadCounts    = [];

    /** How long "Mute" lasts; "always" is stored as a far-future date. */
    private const MUTE_OPTIONS = ['8h' => '+8 hours', '1w' => '+1 week', 'always' => '9999-12-31 00:00:00'];
    
    // Section toggle states
    public bool $showFavorites = true;
    public bool $showChats = true;
    public bool $showArchived = false;
    
    #[Locked]
    public array $messages        = [];
    public array $searchResults   = [];

    // Sidebar conversation search
    public string $conversationSearch = '';
    
    // Unread filter
    #[Url(as: 'unread')]
    public bool $showUnreadOnly = false;

    public ?Conversation $selectedConversation   = null;

    // Locked: every message query is scoped by this ID, so the browser must never
    // be able to set it directly. It only changes through selectConversation().
    #[Locked]
    public ?int          $selectedConversationId = null;

    /** Text body being composed */
    public string $body = '';

    /** Its bold, colours, lists… as JSON from the message box (App\Services\RichText). */
    public string $bodyFormat = '';

    /** Files waiting in the message box; each one is sent as its own message. */
    public array $attachments = [];

    /** Upload target: chat.js uploads picked, dropped or pasted files here one at a time. */
    public $incoming = null;

    /** Voice message recorded in the browser, uploaded just before sendVoiceNote(). */
    public $voiceNote = null;

    /** Forward modal ─────────────────────── */
    public bool   $showForwardModal    = false;
    public ?int   $forwardingMessageId = null;
    public string $forwardSearch       = '';
    public string $forwardExtraText    = '';

    /**
     * Preview data for the message being forwarded, shown in the modal card.
     * Shape: ['sender_name', 'sender_initial', 'body', 'type', 'sent_at']
     */
    public array $forwardingMessagePreview = [];

    /**
     * The selected recipient conversation for forwarding.
     * Shape: ['id', 'other_name', 'other_initial', 'avatar_url'] or []
     */
    public array $forwardSelectedTarget = [];

    /**
     * Plain array — avoids Livewire's array_merge crash.
     * Shape: [['id' => int, 'other_name' => string, 'other_initial' => string], …]
     */
    public array $forwardTargets = [];

    /** Reply state ───────────────────────── */
    public ?int   $replyingToMessageId  = null;

    /**
     * Plain array — safe for Livewire serialization.
     * Shape: ['id', 'sender_name', 'body', 'type']
     */
    public array  $replyingToPreview   = [];

    /** Per-conversation draft bodies — keyed by conversation ID */
    public array $draftBodies = [];
    public array $draftFormats = [];

    /** "Message info" panel for one of my messages: sent / delivered / read times. Empty = closed. */
    public array $messageInfo = [];

    /** New group popup ───────────────────── */
    public bool   $showGroupModal = false;
    public string $groupName      = '';
    public string $groupSearch    = '';
    /** Ids of the people picked (the checkboxes send them as text). */
    public array  $groupPeople    = [];
    public $groupPhoto = null;

    /** Edit message state ─────────────────── */
    public ?int   $editingMessageId = null;
    public string $editBody         = '';
    public string $editFormat       = '';

    /** Files tab state ─────────────────── */
    public string $activeTab = 'chat';
    public array  $conversationFiles = [];

    /** Photos tab state ─────────────────── */
    public array  $conversationPhotos = [];

    /** Message search within conversation ── */
    public string $msgSearch        = '';
    public array  $msgSearchResults = [];

    /** Load more messages ── */
    public bool $hasMoreMessages    = false;
    public ?int $oldestLoadedMsgId  = null;
    /** True after jumping to an old message: newer messages exist below what is loaded. */
    public bool $hasNewerMessages   = false;

    public string $search       = '';

    /** Announcements: unread count for the sidebar, and the admin's draft. */
    public int $unreadAnnouncements = 0;

    /** Ids of the people this user has blocked (for the Block / Unblock labels). */
    public array $blockedUserIds = [];
    public string $announcementBody = '';

    /** 'empty' | 'chat' | 'requests' | 'announcements' | 'starred' | 'tasks' | 'threads' | 'search' */
    public string $activeScreen = 'empty';

    /*
    |--------------------------------------------------------------------------
    | LISTENERS
    |--------------------------------------------------------------------------
    */

    protected $listeners = [
        'refreshPendingData'      => 'refreshPendingData',
        'refreshConversationData' => 'refreshConversationData',
        'markConversationRead'    => 'markConversationRead',
        'refreshSidebarForConv'   => 'refreshSidebarForConv',
    ];

    /*
    |--------------------------------------------------------------------------
    | LIFECYCLE
    |--------------------------------------------------------------------------
    */

    public function mount(): void
    {
        $this->side = match (true) {
            request()->routeIs('chat.groups') => 'groups',
            request()->routeIs('chat.teams')  => 'teams',
            default                           => $this->side,
        };
        Conversation::selfChatOf(auth()->id());   // everyone has a chat with themselves
        $this->loadConversations();
        $this->loadPendingRequests();
        $this->loadSentRequests();
        $this->loadUnreadAnnouncements();
        $this->loadBlockedUserIds();
        $this->loadNewTasks();
        $this->loadNewThreads();

        // Opened from an announcement notification
        if (request()->boolean('announcements')) {
            $this->openAnnouncements();
        }

        // Opened from a task notification
        if (request()->boolean('tasks')) {
            $this->openTasks();
        }

        // Opened from a chat request notification
        if (request()->boolean('requests')) {
            $this->openRequests();
        }

        // Opened from a thread notification
        if ($thread = request()->integer('thread')) {
            $this->openThreadOf($thread);
        }

        // Opened from a group's invite link
        if ($code = session()->pull('join')) {
            $this->openInvite($code);
        }

        // Auto-open conversation if conversation ID is in URL (for popup windows)
        if (request()->has('conversation')) {
            $conversationId = (int) request()->get('conversation');
            $conversation = Conversation::find($conversationId);
            
            // Verify user has access to this conversation
            if ($conversation && $this->isParticipant($conversationId)) {
                $this->selectConversation($conversationId);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | DATA LOADERS
    | Always call ->all() at the end so the result is a plain PHP array,
    | never an Eloquent Collection.
    |--------------------------------------------------------------------------
    */

    public function loadConversations(): void
    {
        $userId = auth()->id();
        if ($this->openFolder && ! $this->myFolders()->whereKey($this->openFolder)->exists()) $this->openFolder = null;
        $inFolder = $this->openFolder && trim($this->conversationSearch) === '';

        $query = Conversation::query()
            ->where('status', 'accepted')
            ->withParticipant($userId)
            // A search looks everywhere, and a folder has chats, groups and teams together
            ->when($inFolder, fn ($q) => $q->whereIn('id', DB::table('chat_folder_items')
                ->where('folder_id', $this->openFolder)->select('conversation_id')))
            ->when(! $inFolder && trim($this->conversationSearch) === '', fn ($q) => $q->onSide($this->side))
            // Exclude conversations deleted by THIS user; a team always stays in the list
            ->where(fn ($q) => $q->where('is_team', true)->orWhereNotExists(function ($query) use ($userId) {
                $query->select(DB::raw(1))
                    ->from('conversation_user')
                    ->whereColumn('conversation_user.conversation_id', 'conversations.id')
                    ->where('conversation_user.user_id', $userId)
                    ->where('conversation_user.is_deleted', true);
            }));

        // Apply search filter if search term exists
        if (trim($this->conversationSearch) !== '') {
            $searchTerm = '%' . trim($this->conversationSearch) . '%';
            $withText = Conversation::withText($userId, $searchTerm);

            $query->where(function ($q) use ($searchTerm, $userId, $withText) {
                // Search by other user's name
                $q->whereHas('userOne', function ($userQuery) use ($searchTerm, $userId) {
                    $userQuery->where('id', '!=', $userId)
                              ->where('name', 'like', $searchTerm);
                })
                ->orWhereHas('userTwo', function ($userQuery) use ($searchTerm, $userId) {
                    $userQuery->where('id', '!=', $userId)
                              ->where('name', 'like', $searchTerm);
                })
                // Search by group name
                ->orWhere(fn ($group) => $group->where('is_group', true)->where('name', 'like', $searchTerm))
                ->orSelfChatNamed(auth()->user(), $this->conversationSearch)
                // Search in message content
                ->orWhereIn('id', $withText);
            });
        }

        $allConversations = $query
            ->with(['userOne', 'userTwo', 'latestMessage.sender'])
            ->latest('last_message_at')
            ->get()
            ->all();          // <── plain array, never Collection

        $unread = Conversation::unreadCounts($userId);
        $this->unreadCounts = [];
        foreach ($allConversations as $conv) {
            $this->unreadCounts[$conv->id] = $conv->unread_count = $unread[$conv->id] ?? 0;
        }

        // Load favorite IDs and sort_order for this user — both as plain scalar arrays
        // so they survive Livewire dehydration/rehydration without being wiped by find().
        $pivotRows = DB::table('conversation_user')
            ->where('user_id', $userId)
            ->get(['conversation_id', 'is_favorite', 'sort_order', 'muted_until', 'draft', 'draft_format', 'is_archived']);

        // Unsent drafts, kept in the database so they survive a page reload
        $this->draftBodies = $pivotRows
            ->filter(fn ($row) => trim((string) $row->draft) !== '')
            ->mapWithKeys(fn ($row) => [(string) $row->conversation_id => $row->draft])
            ->all();
        $this->draftFormats = $pivotRows
            ->filter(fn ($row) => $row->draft_format && isset($this->draftBodies[(string) $row->conversation_id]))
            ->mapWithKeys(fn ($row) => [(string) $row->conversation_id => $row->draft_format])
            ->all();

        $now = now();
        $this->mutedConvIds = $pivotRows
            ->filter(fn ($row) => $row->muted_until && $now->lt($row->muted_until))
            ->pluck('conversation_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $this->archivedConvIds = $pivotRows
            ->filter(fn ($row) => (bool) $row->is_archived)
            ->pluck('conversation_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        // Like the numbers in the menu: muted and archived chats don't count
        $filed = ChatFolder::itemsOf($userId)->orderBy('folder_id')->get(['folder_id', 'conversation_id']);
        $quiet = [...$this->mutedConvIds, ...$this->archivedConvIds];
        $this->folderOf  = $filed->groupBy('conversation_id')->map(fn ($rows) => $rows->map(fn ($row) => (int) $row->folder_id)->all())->all();
        $this->folderNew = $filed
            ->filter(fn ($row) => isset($unread[$row->conversation_id]) && ! in_array((int) $row->conversation_id, $quiet, true))
            ->countBy(fn ($row) => (int) $row->folder_id)->all();

        $this->favoriteConvIds = $pivotRows
            ->where('is_favorite', true)
            ->pluck('conversation_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        // Build sort_order map: conv_id => sort_order (null if not set)
        $sortOrderMap = $pivotRows->pluck('sort_order', 'conversation_id')
            ->map(fn ($v) => $v !== null ? (int) $v : null)
            ->all();

        // Separate favorites and regular chats
        $favorites = [];
        $regular   = [];
        $archived  = [];   // newest first, from the query order

        foreach ($allConversations as $conv) {
            $conv->_sort_order = $sortOrderMap[$conv->id] ?? null;
            if (in_array($conv->id, $this->archivedConvIds, true)) {
                $archived[] = $conv;
            } elseif (! $inFolder && in_array($conv->id, $this->favoriteConvIds, true)) {
                $favorites[] = $conv;
            } else {
                $regular[] = $conv;
            }
        }

        // Sort each section: user-defined sort_order first, then by last_message_at
        $sortFn = function ($a, $b) {
            $aSort = $a->_sort_order;
            $bSort = $b->_sort_order;

            // Both have custom sort → compare numerically
            if ($aSort !== null && $bSort !== null) return $aSort <=> $bSort;
            // Only one has custom sort → sorted one goes first
            if ($aSort !== null) return -1;
            if ($bSort !== null) return 1;
            // Neither sorted → keep last_message_at desc (already from query)
            return 0;
        };

        usort($favorites, $sortFn);
        if (! $inFolder) usort($regular, $sortFn);   // a folder is always newest first

        $this->favorites = $favorites;
        $this->conversations = $regular;
        $this->archived = $archived;

        // Filter by unread if checkbox is checked
        if ($this->showUnreadOnly) {
            $this->favorites = array_values(array_filter($this->favorites, function ($conv) {
                return isset($conv->unread_count) && $conv->unread_count > 0;
            }));
            $this->conversations = array_values(array_filter($this->conversations, function ($conv) {
                return isset($conv->unread_count) && $conv->unread_count > 0;
            }));
            $this->archived = array_values(array_filter($this->archived, function ($conv) {
                return isset($conv->unread_count) && $conv->unread_count > 0;
            }));
        }

        // Post-process: Hide latestMessage if it's before the user's deletion point
        // Single bulk query instead of one query per conversation (fixes N+1)
        $allConvIds   = array_column(array_merge($this->favorites, $this->conversations, $this->archived), 'id');
        $deletionMap  = DB::table('conversation_user')
            ->where('user_id', $userId)
            ->whereIn('conversation_id', $allConvIds)
            ->whereNotNull('last_seen_message_id')
            ->pluck('last_seen_message_id', 'conversation_id')
            ->all();

        foreach (array_merge($this->favorites, $this->conversations, $this->archived) as $conv) {
            $lastSeenId = $deletionMap[$conv->id] ?? null;
            if ($lastSeenId && $conv->latestMessage && $conv->latestMessage->id <= $lastSeenId) {
                $conv->setRelation('latestMessage', null);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | REALTIME REFRESH
    |--------------------------------------------------------------------------
    */

    public function refreshConversationData(): void
    {
        unset($this->blockState);           // the other person may have blocked / unblocked
        $this->loadConversations();
        $this->loadPendingRequests();
        $this->loadSentRequests();

        // If a conversation is currently open, re-hydrate it from DB so its
        // status and participant data stay fresh (e.g. after a request is accepted).
        if ($this->selectedConversationId) {
            $fresh = Conversation::with(['userOne', 'userTwo'])
                ->find($this->selectedConversationId);

            if ($fresh) {
                $this->selectedConversation = $fresh;
                if ($fresh->is_group) $this->loadMissedGroupMessages();
            }
        }
    }

    /** Add what the open group got since the last message on screen, such as "Asha added Ravi". */
    private function loadMissedGroupMessages(): void
    {
        unset($this->groupMembers, $this->mentionNames, $this->groupMemberNames, $this->groupTicks);
        if ($this->hasNewerMessages) return;   // an old part is shown; "Go to latest" loads them

        $last  = end($this->messages);
        $newer = Message::withTrashed()
            ->where('conversation_id', $this->selectedConversationId)
            ->where('id', '>', $last ? $last->id : $this->clearedUpTo($this->selectedConversationId))
            ->with(['sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview', 'reactions.user'])
            ->oldest('id')
            ->take(50)
            ->get();
        if ($newer->isEmpty()) return;

        $this->messages         = array_merge($this->messages, $newer->all());
        $this->oldestLoadedMsgId ??= $this->messages[0]->id;
        $this->hasNewerMessages = $this->newerMessagesExist();
        if ($this->activeScreen === 'chat') {
            $this->setGroupReadUpTo($this->selectedConversationId, end($this->messages)->id);
            $this->loadConversations();
        }
        $this->dispatch('group-lines-added');
    }

    /**
     * Called from JS when a message.sent arrives for a conversation that is
     * NOT currently open — refreshes sidebar preview + unread counts only.
     */
    public function refreshSidebarForConv(int $conversationId): void
    {
        $this->loadConversations();
    }

    /*
    |--------------------------------------------------------------------------
    | SEARCH
    |--------------------------------------------------------------------------
    */

    public function updatedSearch(): void
    {
        if (mb_strlen(trim($this->search)) < 2) {
            $this->searchResults = [];
            return;
        }

        $term    = '%' . trim($this->search) . '%';
        $authId  = auth()->id();

        $users = User::query()
            ->canSignIn()
            ->where(fn($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term)
                ->orWhere('job_title', 'like', $term)->orWhere('department', 'like', $term))
            ->limit(8)
            ->get();

        // Pre-load all conversations between auth user and found users in ONE query
        $userIds = $users->pluck('id')->all();
        $convMap = Conversation::query()
            ->where(function ($q) use ($authId, $userIds) {
                $q->where('user_one_id', $authId)->whereIn('user_two_id', $userIds);
            })
            ->orWhere(function ($q) use ($authId, $userIds) {
                $q->where('user_two_id', $authId)->whereIn('user_one_id', $userIds);
            })
            ->get(['id', 'user_one_id', 'user_two_id', 'status'])
            ->keyBy(fn($c) => $c->user_one_id === $authId ? $c->user_two_id : $c->user_one_id);

        // Attach conversation data to each user result
        // Privacy: only admins see emails (S-3 security fix). Others see the one they typed in full.
        $typed = mb_strtolower(trim($this->search));
        $this->searchResults = $users->map(fn($u) => [
            'id'       => $u->id,
            'name'     => $u->name . ($u->id === $authId ? ' (You)' : ''),
            'email'    => auth()->user()->is_admin || mb_strtolower($u->email) === $typed ? $u->email : null,
            'work'     => $u->work(),
            'is_admin' => $u->is_admin,
            'profile_image' => $u->profile_image, // Add profile image
            'conv'     => $convMap->has($u->id) ? [
                'id'         => $convMap[$u->id]->id,
                'status'     => $convMap[$u->id]->status,
                'user_one_id'=> $convMap[$u->id]->user_one_id,
                'user_two_id'=> $convMap[$u->id]->user_two_id,
            ] : null,
        ])->all();
    }

    public function clearSearch(): void
    {
        $this->search        = '';
        $this->searchResults = [];
    }

    /**
     * Update conversation list when sidebar search changes.
     */
    public function updatedConversationSearch(): void
    {
        $this->loadConversations();
    }

    /**
     * Update conversation list when unread filter changes.
     */
    public function updatedShowUnreadOnly(): void
    {
        $this->loadConversations();
    }

    /**
     * Clear sidebar conversation search.
     */
    public function clearConversationSearch(): void
    {
        $this->conversationSearch = '';
        $this->loadConversations();
    }

    /*
    |--------------------------------------------------------------------------
    | CONVERSATIONS
    |--------------------------------------------------------------------------
    */

    public function startConversation(int $userId, string $note = ''): void
    {
        $authId = auth()->id();

        if ($userId === $authId) {   // my own chat, always there
            $this->clearSearch();
            $this->openChat(Conversation::selfChatOf($authId)->id);
            return;
        }

        $conversation = $this->findConversationBetween($authId, $userId);

        if (! $conversation) {
            // No new requests to suspended accounts
            if (! User::whereKey($userId)->canSignIn()->exists()) {
                $this->clearSearch();
                return;
            }

            // No new requests between people where one blocked the other
            if (User::blockedBetween($authId, $userId)) {
                $this->clearSearch();
                $this->dispatch('drop-send-error', message: "You can't start a chat with this person.");
                return;
            }

            $conversation = $this->createConversation($authId, $userId, $note);
        }

        $this->clearSearch();
        $this->loadConversations();
        $this->loadPendingRequests();
        $this->loadSentRequests();

        if ($conversation->status === 'accepted') {
            $this->openChat($conversation->id);
        } else {
            $this->openRequests($conversation->user_one_id === $authId ? 'sent' : 'received');
        }
    }

    /*
    |--------------------------------------------------------------------------
    | NEW GROUP — anyone can make one, from people they already chat with
    |--------------------------------------------------------------------------
    */

    public function openGroupModal(): void
    {
        $this->closeGroupPanel();
        $this->closeGroupModal();
        $this->showGroupModal = true;
    }

    public function closeGroupModal(): void
    {
        $this->reset('showGroupModal', 'groupName', 'groupSearch', 'groupPeople', 'groupPhoto');
        $this->resetErrorBag(['groupName', 'groupPeople', 'groupPhoto']);
    }

    /**
     * Everyone this user can add: people with an accepted chat who can sign in,
     * where neither has blocked the other.
     */
    #[Computed]
    public function groupContacts(): array
    {
        $authId = auth()->id();

        $ids = Conversation::where('status', 'accepted')
            ->where('is_group', false)
            ->withParticipant($authId)
            ->get(['user_one_id', 'user_two_id'])
            ->map(fn ($c) => $c->user_one_id === $authId ? $c->user_two_id : $c->user_one_id)
            ->reject(fn ($id) => $id === $authId);

        return User::whereIn('id', $ids)
            ->canSignIn()
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('user_blocks')->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('blocker_id', $authId)->whereColumn('blocked_id', 'users.id'))
                ->orWhere(fn ($q) => $q->where('blocked_id', $authId)->whereColumn('blocker_id', 'users.id'))))
            ->orderBy('name')
            ->get(['id', 'name', 'profile_image', 'job_title', 'department'])
            ->all();
    }

    /** Names of the people in the open group, "You" last. */
    #[Computed]
    public function groupMemberNames(): array
    {
        if (! $this->selectedConversation?->is_group) return [];

        $names = $this->selectedConversation->members()
            ->orderBy('name')->pluck('users.name', 'users.id')->all();
        if (isset($names[auth()->id()])) {
            unset($names[auth()->id()]);
            $names[] = 'You';
        }

        return array_values($names);
    }

    public function removeGroupPerson(int $userId): void
    {
        $this->groupPeople = array_values(array_filter($this->groupPeople, fn ($id) => (int) $id !== $userId));
    }

    public function updatedGroupPhoto(): void
    {
        $this->resetErrorBag('groupPhoto');
        if (! $this->groupPhoto) return;
        $this->groupPhotoRemoved = false;

        try {
            $this->validateOnly('groupPhoto', ['groupPhoto' => $this->groupRules()['groupPhoto']], $this->groupMessages());
        } catch (ValidationException $e) {
            $this->groupPhoto = null;
            throw $e;
        }
    }

    private function groupRules(): array
    {
        return [
            'groupName'  => 'required|string|max:60',
            'groupPhoto' => 'nullable|file|mimes:jpg,jpeg,png,webp,gif|max:5120',
        ];
    }

    private function groupMessages(): array
    {
        return [
            'groupName.required' => 'Give the group a name.',
            'groupName.max'      => 'Keep the name under 60 characters.',
            'groupPhoto.mimes'   => 'Choose a JPG, PNG, WebP or GIF photo.',
            'groupPhoto.max'     => 'That photo is too big. It can be up to 5 MB.',
        ];
    }

    public function createGroup(): void
    {
        $authId          = auth()->id();
        $this->groupName = $this->tidyGroupName($this->groupName);

        $this->validate($this->groupRules(), $this->groupMessages());

        $people = collect($this->pickedPeople($this->groupContacts))->keys();
        if ($people->count() < Conversation::GROUP_MIN_MEMBERS - 1) {
            throw ValidationException::withMessages(['groupPeople' => 'Choose at least ' . (Conversation::GROUP_MIN_MEMBERS - 1) . ' people.']);
        }
        if ($people->count() > Conversation::GROUP_MAX_MEMBERS - 1) {
            throw ValidationException::withMessages(['groupPeople' => 'A group can have up to ' . Conversation::GROUP_MAX_MEMBERS . ' people, including you.']);
        }

        $photo = $this->groupPhoto?->store('group-photos', 'public');

        $group = DB::transaction(function () use ($authId, $people, $photo) {
            $group = Conversation::create([
                'is_group'        => true,
                'name'            => $this->groupName,
                'photo'           => $photo,
                'created_by'      => $authId,
                'status'          => 'accepted',
                'last_message_at' => now(),
            ]);
            $group->members()->attach($people->mapWithKeys(fn ($id) => [$id => ['role' => 'member']])
                ->put($authId, ['role' => 'admin'])->all());

            return $group;
        });

        $this->closeGroupModal();
        $this->broadcastConversationUpdate($group, ...$people->all());
        $this->openChat($group->id);
        $this->dispatch('group-created');
    }

    public function openExistingConversation(int $userId): void
    {
        $conversation = $this->findConversationBetween(auth()->id(), $userId);
        if ($conversation) $this->openChat($conversation->id);
        $this->clearSearch();
    }

    public function selectConversation(int $conversationId): void
    {
        $this->messageInfo = [];   // info panels belong to the chat that was open
        $this->closeGroupPanel();
        $this->closePollWindows();
        $this->closeThread();

        // ── Authorization: user must be a participant ──────────────────────
        $authId       = auth()->id();
        $conversation = Conversation::where('id', $conversationId)
            ->withParticipant($authId)
            ->first();
        abort_unless($conversation !== null, 403);

        // ── Not accepted yet: show the request, never the chat itself ──────
        if ($conversation->status !== 'accepted') {
            $this->openRequests($conversation->user_two_id === $authId ? 'received' : 'sent');
            return;
        }

        // ── Un-delete conversation if user is opening a deleted one ────────
        // This happens when user searches and opens a previously deleted conversation
        DB::table('conversation_user')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $authId)
            ->where('is_deleted', true)
            ->update([
                'is_deleted' => false,
                'deleted_at' => null,
                'updated_at' => now(),
            ]);

        // ── Save current draft before switching ───────────────────────────
        if ($this->selectedConversationId) {
            $this->storeDraft($this->selectedConversationId, $this->body, $this->bodyFormat);
        }

        $this->selectedConversation   = Conversation::with(['userOne', 'userTwo'])
            ->findOrFail($conversationId);
        $this->selectedConversationId = $conversationId;
        $this->showSideOf($conversation);
        $this->groupTaskTab           = 'todo';
        $this->boardAllDone           = false;
        $this->switchNotesTo($conversationId);
        $this->showTodDay('');
        $this->stopPicking();
        $this->activeTab = match (true) {
            $this->activeTab === 'tasks' && ! $conversation->is_group,
            $this->activeTab === 'notes' && (! $conversation->is_group || $conversation->is_team),
            $this->activeTab === 'tod' && ! $conversation->is_team => 'chat',
            default => $this->activeTab,
        };

        // ── Restore draft for the new conversation ────────────────────────
        $this->body       = $this->draftBodies[(string) $conversationId] ?? '';
        $this->bodyFormat = $this->draftFormats[(string) $conversationId] ?? '';
        $this->resetErrorBag('attachments');

        $this->loadLatestMessages($conversationId);

        $this->activeScreen    = 'chat';

        $this->markMessagesDelivered($conversationId);
        $this->markMessagesRead($conversationId);
        $this->loadConversations();
        $this->loadConversationFiles($conversationId);
        $this->loadConversationPhotos($conversationId);
        $this->dispatch('scroll-to-bottom');
    }

    /**
     * Switch between the chat, files and photos tabs
     */
    public function setActiveTab(string $tab): void
    {
        $this->activeTab = $tab;
        $this->stopPicking();

        // Load data for the new tab if needed
        if ($this->selectedConversationId) {
            if ($tab === 'files') {
                $this->loadConversationFiles($this->selectedConversationId);
            } elseif ($tab === 'photos') {
                $this->loadConversationPhotos($this->selectedConversationId);
            }
        }
    }

    /**
     * Load all files (images & attachments) from the selected conversation
     */
    public function loadConversationFiles(int $conversationId): void
    {
        $authId = auth()->id();

        if (! $this->isParticipant($conversationId)) {
            $this->conversationFiles = [];
            return;
        }

        // Get deletion record to filter old files (same as messages)
        $deletionRecord = DB::table('conversation_user')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $authId)
            ->whereNotNull('last_seen_message_id')
            ->first();

        // Only show 'file' type messages, NOT 'image' type
        $fileQuery = Message::where('conversation_id', $conversationId)
            ->where('type', 'file') // Changed from whereIn to where
            ->whereNotNull('file_path');

        // Filter files sent after deletion
        if ($deletionRecord && $deletionRecord->last_seen_message_id) {
            $fileQuery->where('id', '>', $deletionRecord->last_seen_message_id);
        }

        $files = $fileQuery
            ->with('sender:id,name')
            ->latest('id')
            ->get();
        $files = $this->withThreadFiles($files, $conversationId, 'file');

        $mayDelete = $this->mayDeleteShared();
        $this->conversationFiles = $files->map(function ($message) use ($mayDelete) {
            $filePath = $message->file_path;
            $fileName = $message->file_name ?? basename($filePath);
            $extension = pathinfo($fileName, PATHINFO_EXTENSION);
            $fileSize = 0;

            try {
                $disk = Storage::disk(Message::diskFor($filePath));
                if ($disk->exists($filePath)) {
                    $fileSize = $disk->size($filePath);
                }
            } catch (\Exception $e) {
                // Ignore file size errors
            }

            return [
                'id' => $message instanceof ThreadReply ? 'thread-' . $message->id : $message->id,
                'name' => $fileName,
                'extension' => strtolower($extension),
                'size' => $fileSize,
                'size_formatted' => $this->formatFileSize($fileSize),
                'url' => $message->fileUrl(),
                'type' => $message->type,
                'sent_at' => $message->created_at->format('M j, Y'),
                'sender_name' => $message->sender->name ?? 'Unknown',
                'can_delete' => $mayDelete($message),
            ];
        })->all();
    }

    /** Photos or files sent in the threads of a group, put between those of the chat itself. */
    private function withThreadFiles($files, int $conversationId, string $type)
    {
        if (! $this->isGroup($conversationId)) return $files;

        $roots   = Message::withTrashed()->where('conversation_id', $conversationId)->notClearedBy(auth()->id())->select('messages.id');
        $replies = ThreadReply::whereIn('message_id', $roots)->where('type', $type)->with('sender:id,name')->latest('id')->get();

        return $files->concat($replies)->sortByDesc('created_at')->values();
    }

    /**
     * Format file size in human-readable format
     */
    private function formatFileSize(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2) . ' GB';
        } elseif ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        } elseif ($bytes >= 1024) {
            return number_format($bytes / 1024, 2) . ' KB';
        }
        return $bytes . ' B';
    }

    /**
     * Load all photos (image messages) from the selected conversation
     */
    public function loadConversationPhotos(int $conversationId): void
    {
        $authId = auth()->id();

        if (! $this->isParticipant($conversationId)) {
            $this->conversationPhotos = [];
            return;
        }

        // Get deletion record to filter old photos
        $deletionRecord = DB::table('conversation_user')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $authId)
            ->whereNotNull('last_seen_message_id')
            ->first();

        $photoQuery = Message::where('conversation_id', $conversationId)
            ->where('type', 'image')
            ->whereNotNull('file_path');

        // Filter photos sent after deletion
        if ($deletionRecord && $deletionRecord->last_seen_message_id) {
            $photoQuery->where('id', '>', $deletionRecord->last_seen_message_id);
        }

        $photos = $photoQuery
            ->with('sender:id,name')
            ->latest('id')
            ->get();
        $photos = $this->withThreadFiles($photos, $conversationId, 'image');

        $mayDelete = $this->mayDeleteShared();
        $this->conversationPhotos = $photos->map(function ($message) use ($mayDelete) {
            $filePath = $message->file_path;
            $fileName = $message->file_name ?? basename($filePath);

            return [
                'id' => $message instanceof ThreadReply ? 'thread-' . $message->id : $message->id,
                'message_id' => $message instanceof ThreadReply ? $message->message_id : $message->id, // For lightbox navigation
                'name' => $fileName,
                'url' => $message->fileUrl(),
                'thumbnail_url' => $message->fileUrl(), // For now, same as full image
                'sent_at' => $message->created_at->format('M j, Y'),
                'sender_name' => $message->sender->name ?? 'Unknown',
                'can_delete' => $mayDelete($message),
            ];
        })->all();
    }

    /**
     * Mark conversation as unread by clearing read_at on recent messages.
     * Useful for reminding user to reply later.
     */
    public function markAsUnread(int $conversationId): void
    {
        // Verify user has access
        $authId = auth()->id();
        $conversation = Conversation::where('id', $conversationId)
            ->withParticipant($authId)
            ->first();

        if (!$conversation || $conversation->isSelf()) return;   // my own notes are never unread

        // Mark only the LAST message from the other user as unread
        // (Microsoft Teams style - just 1 message for reminder)
        if ($conversation->is_group) {
            $lastId = Message::where('conversation_id', $conversationId)
                ->fromPeople()
                ->where('sender_id', '!=', $authId)
                ->where('id', '>', $this->clearedUpTo($conversationId))
                ->max('id');
            // Only my own badge: what others see as read by me stays as it is
            if ($lastId) $this->setGroupReadUpTo($conversationId, $lastId - 1, tellSenders: false);
        } else {
            Message::where('conversation_id', $conversationId)
                ->where('sender_id', '!=', $authId)
                ->whereNotNull('read_at')
                ->where('id', '>', $this->clearedUpTo($conversationId))
                ->latest('id')
                ->take(1)
                ->update(['read_at' => null, 'read_hidden' => false]);
        }

        // Close the current conversation (switch to empty state)
        // This mimics Microsoft Teams behavior
        if ($this->selectedConversationId === $conversationId) {
            $this->storeDraft($conversationId, $this->body, $this->bodyFormat);   // keep what was typed
            $this->selectedConversation = null;
            $this->selectedConversationId = null;
            $this->messages = [];
            $this->body = $this->bodyFormat = '';
            $this->activeScreen = 'chat';
        }

        // Refresh sidebar to show unread badge
        $this->loadConversations();

        // Broadcast to the message sender to refresh their sidebar
        // This updates their tick from blue to grey
        // (in a group the ticks stay, so nobody else needs to know)
        if (! $conversation->is_group) {
            $this->broadcastConversationUpdate($conversation, ...$conversation->recipientIds($authId));
        }

        // Close the menu via JS
        $this->dispatch('close-conv-menu', conversationId: $conversationId);
    }

    /**
     * Delete conversation for CURRENT USER only (not both users).
     * Uses conversation_user pivot table to track per-user deletion.
     */
    public function deleteConversation(int $conversationId): void
    {
        // Verify user has access
        $authId = auth()->id();
        $conversation = Conversation::where('id', $conversationId)
            ->withParticipant($authId)
            ->first();

        if (!$conversation) return;

        // Get the last message ID before deletion
        $lastMessageId = Message::where('conversation_id', $conversationId)->max('id');

        // Mark as deleted for THIS user only (not both users)
        DB::table('conversation_user')->updateOrInsert(
            [
                'conversation_id' => $conversationId,
                'user_id' => $authId,
            ],
            [
                'is_deleted' => true,
                'deleted_at' => now(),
                'last_seen_message_id' => $lastMessageId, // Store last message ID
                'is_archived' => false,   // a chat that comes back starts in the main list
                'updated_at' => now(),
            ]
        );

        ChatFolder::itemsOf($authId)->where('conversation_id', $conversationId)->delete();

        // A deleted chat keeps no draft
        $this->storeDraft($conversationId, '');

        // Close the conversation if it's currently selected
        if ($this->selectedConversationId === $conversationId) {
            $this->selectedConversation = null;
            $this->selectedConversationId = null;
            $this->messages = [];
            $this->body = $this->bodyFormat = '';
            $this->activeScreen = 'chat';
        }

        // Refresh sidebar (deleted conversation won't appear for THIS user)
        $this->loadConversations();

        // Close the menu
        $this->dispatch('close-conv-menu', conversationId: $conversationId);
    }

    /**
     * Mute a chat for this user: no sound or notification for its messages.
     * Unread counts still show, the same as before.
     */
    public function muteConversation(int $conversationId, string $for): void
    {
        $authId = auth()->id();
        if (! isset(self::MUTE_OPTIONS[$for])) return;

        $isParticipant = Conversation::whereKey($conversationId)
            ->withParticipant($authId)
            ->exists();
        if (! $isParticipant) return;

        DB::table('conversation_user')->updateOrInsert(
            ['conversation_id' => $conversationId, 'user_id' => $authId],
            ['muted_until' => \Illuminate\Support\Carbon::parse(self::MUTE_OPTIONS[$for]), 'updated_at' => now()]
        );

        $this->loadConversations();
        $this->dispatch('close-conv-menu', conversationId: $conversationId);
    }

    public function unmuteConversation(int $conversationId): void
    {
        DB::table('conversation_user')
            ->where('conversation_id', $conversationId)
            ->where('user_id', auth()->id())
            ->update(['muted_until' => null, 'updated_at' => now()]);

        $this->loadConversations();
        $this->dispatch('close-conv-menu', conversationId: $conversationId);
    }

    /**
     * Move a chat out of the main list into "Archived" for this user only.
     * New messages keep it there (with its unread count) until it is unarchived.
     */
    public function archiveConversation(int $conversationId): void
    {
        if (! $this->isParticipant($conversationId)) return;

        DB::table('conversation_user')->updateOrInsert(
            ['conversation_id' => $conversationId, 'user_id' => auth()->id()],
            ['is_archived' => true, 'is_favorite' => false, 'updated_at' => now()]
        );

        $this->loadConversations();
        $this->dispatch('close-conv-menu', conversationId: $conversationId);
    }

    public function unarchiveConversation(int $conversationId): void
    {
        DB::table('conversation_user')
            ->where('conversation_id', $conversationId)
            ->where('user_id', auth()->id())
            ->update(['is_archived' => false, 'updated_at' => now()]);

        if (empty($this->archivedConvIds) || $this->archivedConvIds === [$conversationId]) {
            $this->showArchived = false;
        }

        $this->loadConversations();
        $this->dispatch('close-conv-menu', conversationId: $conversationId);
    }

    /**
     * Toggle favorite status for a conversation.
     */
    public function toggleFavorite(int $conversationId): void
    {
        $authId = auth()->id();
        
        // Verify user has access to this conversation
        $conversation = Conversation::where('id', $conversationId)
            ->withParticipant($authId)
            ->first();

        if (!$conversation) return;

        // Get current favorite status
        $record = DB::table('conversation_user')
            ->where('conversation_id', $conversationId)
            ->where('user_id', $authId)
            ->first();

        $currentStatus = $record ? $record->is_favorite : false;

        // Toggle the favorite status
        DB::table('conversation_user')->updateOrInsert(
            [
                'conversation_id' => $conversationId,
                'user_id' => $authId,
            ],
            [
                'is_favorite' => !$currentStatus,
                'updated_at' => now(),
            ]
        );

        // Refresh conversations to update the UI
        $this->loadConversations();

        // Close the menu
        $this->dispatch('close-conv-menu', conversationId: $conversationId);
    }

    /**
     * Persist a user-defined conversation order.
     *
     * Called from JS after drag-and-drop reorder.
     * $orderedIds: flat array of conversation IDs in the new order,
     *              covering BOTH favorites and regular (each section ordered independently).
     * We write a sort_order value (0-based index) per section so the two sections
     * stay separate while still being individually sortable.
     *
     * @param  array<int>  $favIds      Favorite conv IDs in new order
     * @param  array<int>  $regularIds  Regular conv IDs in new order
     */
    public function reorderConversations(array $favIds, array $regularIds): void
    {
        $authId = auth()->id();

        // Build [conv_id => sort_order] maps for each section
        $updates = [];

        foreach ($favIds as $idx => $convId) {
            $updates[(int) $convId] = $idx;
        }
        foreach ($regularIds as $idx => $convId) {
            $updates[(int) $convId] = $idx;
        }

        if (empty($updates)) return;

        // Verify all conversations belong to this user (security check)
        $validIds = Conversation::query()
            ->where('status', 'accepted')
            ->withParticipant($authId)
            ->whereIn('id', array_keys($updates))
            ->pluck('id')
            ->all();

        foreach ($validIds as $convId) {
            // UPDATE only — never overwrite is_favorite here (same-section reorder)
            $affected = DB::table('conversation_user')
                ->where('conversation_id', $convId)
                ->where('user_id', $authId)
                ->update(['sort_order' => $updates[$convId], 'updated_at' => now()]);

            if ($affected === 0) {
                // Row doesn't exist yet — safe to insert with is_favorite=false
                // because this path is only reached for same-section reorder
                DB::table('conversation_user')->insertOrIgnore([
                    'conversation_id' => $convId,
                    'user_id'         => $authId,
                    'sort_order'      => $updates[$convId],
                    'is_favorite'     => false,
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);
            }
        }

        // Re-load so $favorites/$conversations reflect new order
        $this->loadConversations();
    }

    /**
     * Called when a conversation is dragged ACROSS sections (regular ↔ favourites).
     * Sets is_favorite + sort_order for ALL conversations in one DB transaction
     * so the two values can never get out of sync.
     */
    public function reorderWithFavoriteToggle(
        int   $conversationId,
        bool  $makeFavorite,
        array $favIds,
        array $regularIds
    ): void {
        $authId = auth()->id();

        $exists = Conversation::where('id', $conversationId)
            ->where('status', 'accepted')
            ->withParticipant($authId)
            ->exists();

        if (! $exists) return;

        // Build full update map: conv_id → [sort_order, is_favorite]
        // This writes BOTH columns together so is_favorite is never left stale.
        $allUpdates = [];
        foreach ($favIds as $idx => $convId) {
            $allUpdates[(int) $convId] = ['sort_order' => $idx, 'is_favorite' => true];
        }
        foreach ($regularIds as $idx => $convId) {
            $allUpdates[(int) $convId] = ['sort_order' => $idx, 'is_favorite' => false];
        }

        // Security: only update convs this user owns
        $validIds = Conversation::query()
            ->where('status', 'accepted')
            ->withParticipant($authId)
            ->whereIn('id', array_keys($allUpdates))
            ->pluck('id')
            ->all();

        DB::transaction(function () use ($validIds, $allUpdates, $authId) {
            foreach ($validIds as $convId) {
                DB::table('conversation_user')->updateOrInsert(
                    ['conversation_id' => $convId, 'user_id' => $authId],
                    [
                        'sort_order'  => $allUpdates[$convId]['sort_order'],
                        'is_favorite' => $allUpdates[$convId]['is_favorite'],
                        'updated_at'  => now(),
                    ]
                );
            }
        });

        $this->loadConversations();
    }

    /**
     * Called from JS after every Livewire commit, passing the array of user IDs
     * currently online (from the presence channel Set).
     *
     * Marks any of MY outgoing messages as delivered if the recipient is online right now.
     * This is the WhatsApp rule: double grey tick = recipient's device is connected.
     */
    public function markDeliveredForOnlineRecipients(array $onlineUserIds): void
    {
        if (empty($onlineUserIds)) return;

        $now = now();
        $updatedMessageIds = [];

        // Find all accepted conversations where the OTHER user is currently online.
        // NOTE: the orWhere must be nested inside a single where() closure to
        // prevent it from escaping the outer `status = 'accepted'` constraint.
        $conversations = Conversation::where('status', 'accepted')
            ->whereColumn('user_one_id', '!=', 'user_two_id')   // my own chat shows no ticks
            ->where(function ($q) use ($onlineUserIds) {
                $q->where(function ($inner) use ($onlineUserIds) {
                    $inner->where('user_one_id', auth()->id())
                          ->whereIn('user_two_id', $onlineUserIds);
                })->orWhere(function ($inner) use ($onlineUserIds) {
                    $inner->where('user_two_id', auth()->id())
                          ->whereIn('user_one_id', $onlineUserIds);
                });
            })
            ->get(['id', 'user_one_id', 'user_two_id']);

        foreach ($conversations as $conv) {
            $undelivered = Message::where('conversation_id', $conv->id)
                ->where('sender_id', auth()->id())
                ->whereNull('delivered_at')
                ->get(['id', 'conversation_id', 'sender_id']);

            foreach ($undelivered as $msg) {
                $msg->update(['delivered_at' => $now]);
                $updatedMessageIds[] = $msg->id;
                // No toOthers() — sender needs this on their own user.{id} channel.
                broadcast(new MessageDelivered(
                    $msg->id,
                    $msg->conversation_id,
                    $now->toISOString(),
                    auth()->id()
                ));
            }
        }

        if (! $updatedMessageIds) $this->skipRenderIfAlone();

        // Sync the in-memory messages array so Livewire re-renders show the
        // correct delivered status and don't overwrite the tick JS just set.
        if (!empty($updatedMessageIds)) {
            foreach ($this->messages as $i => $msg) {
                if (in_array($msg->id, $updatedMessageIds)) {
                    $this->messages[$i]->delivered_at = $now;
                }
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | MARK DELIVERED / READ
    |--------------------------------------------------------------------------
    */

    /**
     * Called from JS when the chat page opens and when a message arrives.
     * Ticks normally turn "delivered" because the sender sees the other person
     * online. When one of the two hides that, the receiving side reports it.
     */
    public function markIncomingDelivered(): void
    {
        $me = auth()->user();

        $ids = Conversation::where('status', 'accepted')
            ->where(fn ($q) => $q->where('user_one_id', $me->id)->orWhere('user_two_id', $me->id))
            ->when($me->show_last_seen !== false, fn ($q) => $q->where(fn ($q) => $q
                ->whereHas('userOne', fn ($u) => $u->where('show_last_seen', false))
                ->orWhereHas('userTwo', fn ($u) => $u->where('show_last_seen', false))))
            ->whereHas('messages', fn ($q) => $q->where('sender_id', '!=', $me->id)->whereNull('delivered_at'))
            ->pluck('id');

        foreach ($ids as $id) $this->markMessagesDelivered($id);

        // In a group the receiving side always reports it
        MessageReceipt::deliver($me->id);
        $this->skipRenderIfAlone();
    }

    /** Last seen was hidden or shown in the profile panel: redraw the header. */
    #[On('privacy-changed')]
    public function refreshPrivacy(): void {}

    private function markMessagesDelivered(int $conversationId): void
    {
        if ($this->isGroup($conversationId)) return;   // see MessageReceipt

        $now = now();

        $undelivered = Message::where('conversation_id', $conversationId)
            ->where('sender_id', '!=', auth()->id())
            ->whereNull('delivered_at')
            ->get(['id', 'sender_id']);
        if ($undelivered->isEmpty()) return;

        Message::whereKey($undelivered->modelKeys())->update(['delivered_at' => $now]);
        foreach ($undelivered as $msg) {
            // No toOthers() — the original sender (msg->sender_id) receives this
            // on their user.{id} channel to update tick icons even if they
            // have switched to a different conversation.
            broadcast(new MessageDelivered($msg->id, $conversationId, $now->toISOString(), $msg->sender_id));
        }
    }

    private function markMessagesRead(int $conversationId): void
    {
        if ($this->isGroup($conversationId)) {
            $this->setGroupReadUpTo($conversationId, (int) Message::withTrashed()->where('conversation_id', $conversationId)->max('id'));
            return;
        }

        $now = now();

        // Fetch the sender IDs before bulk-updating so we can broadcast per-sender.
        $unread = Message::where('conversation_id', $conversationId)
            ->where('sender_id', '!=', auth()->id())
            ->whereNull('read_at')
            ->get(['id', 'sender_id']);

        if ($unread->isEmpty()) return;

        $senderIds = $unread->pluck('sender_id')->unique();
        $shared    = User::shareReadReceipts(auth()->id(), (int) $senderIds->first());

        Message::where('conversation_id', $conversationId)
            ->where('sender_id', '!=', auth()->id())
            ->whereNull('read_at')
            ->update(['read_at' => $now, 'is_read' => true, 'read_hidden' => ! $shared]);

        if (! $shared) return;   // the sender's ticks stay grey

        // Broadcast one MessageRead per unique sender so each sender's user channel fires.
        // No toOthers() — the original sender needs to receive this to flip their tick to blue.
        foreach ($senderIds as $senderId) {
            broadcast(new MessageRead($conversationId, auth()->id(), $now->toISOString(), $senderId, (int) $unread->min('id')));
        }
    }

    /**
     * Called from JS after message.read fires on the open conversation.
     * Reloads the ticks of MY sent messages from the database, so messages read
     * while read receipts were off stay grey.
     */
    public function markConversationRead(int $conversationId, string $readAt): void
    {
        if ((int) $conversationId !== (int) $this->selectedConversationId) {
            $this->skipRenderIfAlone();
            return;
        }

        $fresh = Message::where('conversation_id', $this->selectedConversationId)
            ->where('sender_id', auth()->id())
            ->whereIn('id', array_map(fn ($m) => $m->id, $this->messages))
            ->get(['id', 'delivered_at', 'read_at', 'read_hidden'])
            ->keyBy('id');

        foreach ($this->messages as $i => $msg) {
            if (! $row = $fresh->get($msg->id)) continue;
            $this->messages[$i]->delivered_at = $row->delivered_at;
            $this->messages[$i]->read_at      = $row->read_at;
            $this->messages[$i]->read_hidden  = $row->read_hidden;
        }

        // Keep an open "Message info" panel up to date
        $this->refreshMessageInfo();
    }

    /*
    |--------------------------------------------------------------------------
    | MESSAGING
    |--------------------------------------------------------------------------
    */

    /**
     * A file arrived in $incoming: check it straight away and add it to the
     * files waiting in the message box, so the user knows before pressing Send.
     */
    public function updatedIncoming(): void
    {
        $this->takeIncoming('incoming', 'attachments');
    }

    /** Move an uploaded file from $from to the waiting files in $to ("attachments", or a thread's own list). */
    private function takeIncoming(string $from, string $to): void
    {
        $files = array_values(array_filter(is_array($this->$from) ? $this->$from : [$this->$from]));
        $this->$from = null;

        $problems = [];
        foreach ($files as $file) {
            if (! $file instanceof TemporaryUploadedFile) continue;

            if (count($this->$to) >= self::MAX_ATTACHMENTS) {
                $problems['limit'] = 'You can send up to ' . self::MAX_ATTACHMENTS . ' files at a time.';
                continue;
            }
            if ($why = $this->attachmentProblem($file)) {
                $problems[] = $file->getClientOriginalName() . ': ' . $why;
                continue;
            }
            $this->$to[] = $file;
        }

        if ($problems) {
            // Keep any reason already shown for an earlier file of the same pick
            $shown = $this->getErrorBag()->first($to);
            $this->resetErrorBag($to);
            $this->addError($to, trim($shown . ' ' . implode(' ', array_unique($problems))));
        }
    }

    /** Take one waiting file out of the message box. */
    public function removeAttachment(int $index): void
    {
        unset($this->attachments[$index]);
        $this->attachments = array_values($this->attachments);
        $this->resetErrorBag('attachments');
    }

    /** Why this file can't be sent, or null when it is fine. */
    private function attachmentProblem($file): ?string
    {
        if (! $file instanceof TemporaryUploadedFile) return 'That file couldn\'t be uploaded.';

        $check = Validator::make(['file' => $file], ['file' => self::ATTACHMENT_RULES], [
            'file.max'   => self::ATTACHMENT_MESSAGES['max'],
            'file.mimes' => self::ATTACHMENT_MESSAGES['mimes'],
        ]);

        return $check->fails() ? $check->errors()->first('file') : null;
    }

    /**
     * Replaces Livewire's handler for an upload that failed before reaching us
     * (for example a file over the server's own limit) with a clearer message.
     */
    public function _uploadErrored($name, $errorsInJson, $isMultiple)
    {
        $this->dispatch('upload:errored', name: $name)->self();

        throw ValidationException::withMessages([
            (['incoming' => 'attachments', 'threadIncoming' => 'threadAttachments'][$name] ?? $name) => 'That file couldn\'t be uploaded. Files can be up to 5 MB.',
        ]);
    }

    public function sendMessage(): void
    {
        if (! $this->selectedConversation) return;
        if ($this->selectedConversation->status !== 'accepted') return;
        if ($this->isSendingOff($this->selectedConversation)) {
            if ($this->selectedConversation->is_group) $this->dispatch('drop-send-error', message: 'Only admins can send messages in this group.');
            return;
        }

        $files = array_values(array_filter($this->attachments));
        if (trim($this->body) === '' && ! $files) return;

        $this->mustRender();

        $this->resetErrorBag('attachments');

        // Check every file again: the list is a public property the browser can change
        if (count($files) > self::MAX_ATTACHMENTS) {
            throw ValidationException::withMessages(['attachments' => 'You can send up to ' . self::MAX_ATTACHMENTS . ' files at a time.']);
        }
        foreach ($files as $file) {
            if ($why = $this->attachmentProblem($file)) {
                throw ValidationException::withMessages([
                    'attachments' => ($file instanceof TemporaryUploadedFile ? $file->getClientOriginalName() . ': ' : '') . $why,
                ]);
            }
        }

        // replyingToMessageId is a public property the browser can change, so
        // re-check that the quoted message belongs to this conversation.
        $replyToId = $this->replyingToMessageId
            ? Message::withTrashed()
                ->fromPeople()
                ->where('conversation_id', $this->selectedConversation->id)
                ->whereKey($this->replyingToMessageId)
                ->value('id')
            : null;

        // One message per file, in the order they were added. The text goes with
        // the first one as its caption (or on its own when there are no files),
        // and so does the reply.
        $rows = [];
        foreach ($files as $file) {
            $rows[] = [
                'type'      => str_starts_with((string) $file->getMimeType(), 'image/') ? 'image' : 'file',
                'file_path' => $this->storeChatFile($file, $this->selectedConversation),
                'file_name' => $file->getClientOriginalName(),
            ];
        }
        if (! $rows) $rows[] = ['type' => 'text', 'file_path' => null, 'file_name' => null];

        $this->attachments = [];

        [$text, $format] = RichText::trimmed($this->body, $this->bodyFormat);

        $sentTypes = [];
        foreach ($rows as $i => $row) {
            $message = Message::create($row + [
                'conversation_id' => $this->selectedConversation->id,
                'sender_id'       => auth()->id(),
                'body'            => $i === 0 ? $text : '',
                'body_format'     => $i === 0 ? $format : null,
                'reply_to_id'     => $i === 0 ? $replyToId : null,
            ]);
            $message->load('sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview');

            $this->addOwnMessage($message);
            MessageSent::announce($message);
            if ($i === 0) $this->queueLinkPreview($message);

            $sentTypes[$row['type']] = true;
        }

        $this->selectedConversation->update(['last_message_at' => now()]);
        $this->restoreForRecipient($this->selectedConversation);
        $this->loadConversations();

        $this->body = $this->bodyFormat = '';
        $this->cancelReply();

        // Draft sent — remove from store
        $this->storeDraft($this->selectedConversation->id, '');

        // Refresh files and photos list if image/file was sent
        if (isset($sentTypes['image'])) {
            $this->loadConversationPhotos($this->selectedConversation->id);
        }
        if (isset($sentTypes['file']) || isset($sentTypes['image'])) {
            $this->loadConversationFiles($this->selectedConversation->id);
        }

        $this->dispatch('message-sent');
    }

    /**
     * Send a file/photo to any accepted conversation by dropping it on the
     * sidebar. Called from JS drag-and-drop: the file is uploaded via Livewire's
     * standard WithFileUploads pipeline into $dropAttachment, then this method
     * stores it and creates the Message — without switching the active conversation.
     */
    public $dropAttachment = null;

    /** Returns true only when the file was really sent. */
    /**
     * Send the recorded voice message ($voiceNote) to the open chat.
     * $seconds is the recorder's count: browsers often save files that do not
     * say how long they are, so it is kept with the message.
     */
    public function sendVoiceNote(int $seconds): void
    {
        $conversation = $this->selectedConversation;
        if (! $conversation || $conversation->status !== 'accepted') { $this->voiceNote = null; return; }
        if ($this->isSendingOff($conversation)) { $this->voiceNote = null; return; }
        if (! $this->voiceNote) return;

        $this->mustRender();
        $this->resetErrorBag('voiceNote');
        try {
            $this->validate(['voiceNote' => self::VOICE_RULES], [
                'voiceNote.max'       => 'That voice message is too long to send (5 MB at most).',
                'voiceNote.mimetypes' => 'That recording could not be sent. Please try again.',
            ]);
        } catch (ValidationException $e) {
            $this->voiceNote = null;
            $this->dispatch('drop-send-error', message: $e->validator->errors()->first('voiceNote'));
            throw $e;
        }

        $ext  = self::voiceExtension((string) $this->voiceNote->getMimeType());
        $path = $this->storeChatFile($this->voiceNote, $conversation, \Illuminate\Support\Str::random(40) . '.' . $ext);
        $this->voiceNote = null;

        $replyToId = $this->replyingToMessageId
            ? Message::withTrashed()
                ->where('conversation_id', $conversation->id)
                ->whereKey($this->replyingToMessageId)
                ->value('id')
            : null;

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => auth()->id(),
            'body'            => '',
            'type'            => 'voice',
            'file_path'       => $path,
            'file_name'       => 'Voice message.' . $ext,
            'duration'        => max(1, min(self::VOICE_MAX_SECONDS, $seconds)),
            'reply_to_id'     => $replyToId,
        ]);
        $message->load('sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview');

        $this->addOwnMessage($message);
        $conversation->update(['last_message_at' => now()]);
        $this->restoreForRecipient($conversation);
        $this->loadConversations();

        MessageSent::announce($message);

        $this->cancelReply();
    }

    public function sendDroppedFile(int $conversationId): bool
    {
        $authId = auth()->id();

        // ── Authorization: caller must be a participant ────────────────────
        $conversation = Conversation::where('id', $conversationId)
            ->where('status', 'accepted')
            ->withParticipant($authId)
            ->first();

        if (! $conversation) {
            $this->dispatch('drop-send-error', message: 'Conversation not found.');
            return false;
        }

        if ($this->isSendingOff($conversation)) {
            $this->dispatch('drop-send-error', message: "You can't send messages to this chat.");
            return false;
        }

        if (! $this->dropAttachment) {
            $this->dispatch('drop-send-error', message: 'No file received.');
            return false;
        }

        // ── Validate ───────────────────────────────────────────────────────
        try {
            $this->validate(['dropAttachment' => self::ATTACHMENT_RULES], self::ATTACHMENT_MESSAGES);
        } catch (ValidationException $e) {
            $this->dropAttachment = null;
            $this->addError('dropAttachment', $e->validator->errors()->first());
            $this->dispatch('drop-send-error', message: $e->validator->errors()->first());
            return false;
        }

        $mime     = $this->dropAttachment->getMimeType();
        $type     = str_starts_with($mime, 'image/') ? 'image' : 'file';
        $origName = $this->dropAttachment->getClientOriginalName();
        $filePath = $this->storeChatFile($this->dropAttachment, $conversation);
        $this->dropAttachment = null;

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => $authId,
            'body'            => '',
            'type'            => $type,
            'file_path'       => $filePath,
            'file_name'       => $origName,
            'reply_to_id'     => null,
        ]);

        $message->load('sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview');

        $conversation->update(['last_message_at' => now()]);

        $this->restoreForRecipient($conversation);

        // If the dropped-on conversation is the currently open one, append it live
        if ((int) $this->selectedConversationId === $conversation->id) {
            $this->addOwnMessage($message);
            if ($type === 'image') $this->loadConversationPhotos($conversation->id);
            if ($type !== 'text')  $this->loadConversationFiles($conversation->id);
            $this->dispatch('message-sent');
        }

        $this->loadConversations();
        MessageSent::announce($message);

        $this->dispatch('drop-send-success',
            conversationId: $conversationId,
            fileName: basename($filePath),
            fileType: $type
        );

        return true;
    }

    /**
     * Append a message received via WebSocket.
     * If the chat is open → mark delivered + read immediately.
     * If chat is NOT open → only refresh sidebar (preview + unread count).
     */
    public function appendMessage(array $messageData): void
    {
        $incomingConvId = (int) ($messageData['conversation_id'] ?? 0);

        // ── Sidebar-only update (conversation not currently open) ──────────
        if ($incomingConvId !== (int) $this->selectedConversationId) {
            $this->loadConversations();
            return;
        }

        // ── Active conversation: append message ────────────────────────────
        // The payload comes from the browser, so look the message up inside the
        // open conversation instead of trusting the conversation_id it claims.
        $message = Message::withTrashed()
            ->with(['sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview'])
            ->where('conversation_id', $this->selectedConversationId)
            ->find((int) ($messageData['id'] ?? 0));

        if (! $message) return;

        foreach ($this->messages as $existing) {
            if ($existing->id === $message->id) return; // deduplicate
        }

        // While an old part of the chat is shown, the newest messages are not
        // loaded, so adding this one would leave a gap; it shows on "Go to latest".
        if (! $this->hasNewerMessages) {
            $this->messages[] = $message;
        }                                                                                         

        $now = now();

        if ($this->selectedConversation?->is_group) {
            // Each member has their own place in a group; the message itself stays as it is
            $this->activeScreen === 'chat'
                ? $this->setGroupReadUpTo($incomingConvId, $message->id)
                : MessageReceipt::deliver(auth()->id());
        } elseif ($message->sender_id !== auth()->id()) {   // sent by me on another device: not read by anyone yet
            // Always mark as delivered (recipient's device received it)
            if (! $message->delivered_at) {
                $message->update(['delivered_at' => $now]);
                broadcast(new MessageDelivered(
                    $message->id,
                    $message->conversation_id,
                    $now->toISOString(),
                    $message->sender_id
                ));
            }

            // Only mark as READ if the chat window is actually open and visible.
            // activeScreen === 'chat' means the user is looking at this conversation.
            if ($this->activeScreen === 'chat') {
                $shared = User::shareReadReceipts(auth()->id(), $message->sender_id);
                $message->update(['read_at' => $now, 'is_read' => true, 'read_hidden' => ! $shared]);
                if ($shared) {
                    broadcast(new MessageRead(
                        $message->conversation_id,
                        auth()->id(),
                        $now->toISOString(),
                        $message->sender_id,
                        $message->id
                    ));
                }
            }
        }

        // Do NOT call loadConversations() here — it triggers a full sidebar
        // re-render that wipes JS-managed unread badges on other conversations.
        // JS (updateSidebarForNewMessage) already updated the preview text and
        // the active conversation never shows a badge anyway.
        // Only bump last_message_at in the in-memory conversation so sidebar
        // ordering stays correct after the next natural loadConversations() call.
        if ($this->selectedConversation) {
            $this->selectedConversation->last_message_at = $now;
        }

        // Refresh files/photos if incoming message has attachment
        if ($message->type === 'image') {
            $this->loadConversationPhotos($incomingConvId);
        }
        if ($message->type === 'file' || $message->type === 'image') {
            $this->loadConversationFiles($incomingConvId);
        }

        if (! $this->hasNewerMessages) $this->dispatch('scroll-to-bottom');
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE MESSAGE
    |--------------------------------------------------------------------------
    */

    /** Show a message the user just sent; after a jump, go back to the latest first. */
    private function addOwnMessage(Message $message): void
    {
        if ($this->hasNewerMessages) {
            $this->loadLatestMessages($message->conversation_id);
            $this->dispatch('scroll-to-bottom');
            return;
        }

        $this->messages[] = $message;
    }

    public function deleteMessage(int $messageId): void
    {
        $message = Message::where('id', $messageId)->fromPeople()->firstOrFail();

        $conversationId = $message->conversation_id;
        abort_unless($this->isParticipant($conversationId), 403);   // not in a group they left

        // Your own message, or anyone's in a group where you are an admin
        $conversation = Conversation::find($conversationId);
        $isMine       = $message->sender_id === auth()->id();
        if (! $isMine) {
            abort_unless($conversation->is_group, 403);
            if ($conversation->members()->find(auth()->id())?->pivot->role !== 'admin') {
                $this->dispatch('drop-send-error', message: 'Only group admins can delete other people\'s messages.');
                return;
            }
        }

        $message->removeForEveryone(auth()->id());

        foreach ($this->messages as $i => $msg) {
            if ($msg->id === $messageId) {
                $this->messages[$i]->deleted_at = now();
                break;
            }
        }

        if (! $isMine) {
            // The group sees which admin did it
            $conversation->addSystemLine(auth()->user()->name . ' deleted a message from ' . ($message->sender?->name ?? 'Unknown'), auth()->id());
            unset($this->groupActivity);
            $this->refreshConversationData();
            $this->tellGroup($conversation);
            return;
        }

        $this->loadConversations();
    }

    /** Called from JS when the other user deletes a message. */
    public function handleRemoteDelete(int $messageId): void
    {
        $chatId = (int) $this->selectedConversationId;
        if (in_array($messageId, array_column($this->conversationFiles, 'id'), true)) $this->loadConversationFiles($chatId);
        if (in_array($messageId, array_column($this->conversationPhotos, 'id'), true)) $this->loadConversationPhotos($chatId);

        foreach ($this->messages as $i => $msg) {
            if ($msg->id === $messageId) {
                $this->messages[$i]->deleted_at = now();
                break;
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | EDIT MESSAGE
    |--------------------------------------------------------------------------
    */

    /** Called from JS to enter edit mode for a message. */
    public function startEdit(int $messageId): void
    {
        $message = Message::where('id', $messageId)
            ->where('sender_id', auth()->id())
            ->where('type', 'text')
            ->whereNull('deleted_at')
            ->first();

        if (! $message) return;

        $this->editingMessageId = $messageId;
        $this->editBody         = $message->body ?? '';
        $this->editFormat       = $message->body_format ? json_encode($message->body_format) : '';
    }

    /** Save the edited message body. */
    public function updateMessage(): void
    {
        if (! $this->editingMessageId) return;

        $message = Message::where('id', $this->editingMessageId)
            ->where('sender_id', auth()->id())
            ->where('type', 'text')
            ->whereNull('deleted_at')
            ->firstOrFail();
        abort_unless($this->isParticipant($message->conversation_id), 403);

        if ($this->isSendingOff(Conversation::find($message->conversation_id))) {
            $this->cancelEdit();
            return;
        }

        [$newBody, $newFormat] = RichText::trimmed($this->editBody, $this->editFormat);
        if ($newBody === '') return; // don't allow empty

        $now = now();
        $message->update([
            'body'        => $newBody,
            'body_format' => $newFormat,
            'edited_at'   => $now,
        ]);

        // Update in-memory array so the UI reflects changes immediately
        foreach ($this->messages as $i => $msg) {
            if ($msg->id === $this->editingMessageId) {
                $this->messages[$i]->body        = $newBody;
                $this->messages[$i]->body_format = $newFormat;
                $this->messages[$i]->edited_at = $now;
                break;
            }
        }

        // Broadcast edit to the other participant in realtime
        $conversation = $this->selectedConversation;
        if ($conversation) {
            broadcast(new MessageEdited(
                $message->id,
                $message->conversation_id,
                $newBody,
                $now->toISOString(),
                $conversation->recipientIds(auth()->id()),
                $newFormat !== null,
            ))->toOthers();
        }

        // The link may have changed or gone: fetch or clear its card
        $this->queueLinkPreview($message);

        $this->cancelEdit();
    }

    /** Cancel edit mode without saving. */
    public function cancelEdit(): void
    {
        $this->editingMessageId = null;
        $this->editBody         = '';
        $this->editFormat       = '';
    }

    /*
    |--------------------------------------------------------------------------
    | LOAD MORE (older messages)
    |--------------------------------------------------------------------------
    */

    /** Load the newest 50 messages of a chat (after anything this user cleared). */
    private function loadLatestMessages(int $conversationId): void
    {
        $clearedUpTo = $this->clearedUpTo($conversationId);

        $this->messages = Message::withTrashed()
            ->where('conversation_id', $conversationId)
            ->where('id', '>', $clearedUpTo)
            ->with(['sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview', 'reactions.user'])
            ->latest('id')
            ->take(50)
            ->get()
            ->reverse()
            ->values()
            ->all();

        $this->oldestLoadedMsgId = ! empty($this->messages) ? $this->messages[0]->id : null;
        $this->hasMoreMessages   = $this->oldestLoadedMsgId && Message::withTrashed()
            ->where('conversation_id', $conversationId)
            ->where('id', '<', $this->oldestLoadedMsgId)
            ->where('id', '>', $clearedUpTo)
            ->exists();
        $this->hasNewerMessages  = false;
    }

    /** Whether messages newer than the last loaded one exist. */
    private function newerMessagesExist(): bool
    {
        $last = end($this->messages);

        return $last && Message::withTrashed()
            ->where('conversation_id', $this->selectedConversationId)
            ->where('id', '>', $last->id)
            ->exists();
    }

    /** Scrolling down after a jump to an old message: load the next ones. */
    public function loadNewerMessages(): void
    {
        if (! $this->selectedConversationId || ! $this->hasNewerMessages) return;

        $last  = end($this->messages);
        $newer = Message::withTrashed()
            ->where('conversation_id', $this->selectedConversationId)
            ->where('id', '>', $last ? $last->id : 0)
            ->where('id', '>', $this->clearedUpTo($this->selectedConversationId))
            ->with(['sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview', 'reactions.user'])
            ->oldest('id')
            ->take(30)
            ->get();

        $this->messages         = array_merge($this->messages, $newer->all());
        $this->hasNewerMessages = $this->newerMessagesExist();
    }

    /** "Go to latest" after a jump: show the newest messages again. */
    public function jumpToLatest(): void
    {
        if (! $this->selectedConversationId) return;

        $this->loadLatestMessages($this->selectedConversationId);
        $this->dispatch('scroll-to-bottom');
    }

    /**
     * Called from JS IntersectionObserver when the top sentinel enters view.
     * Prepends 50 messages older than the current oldest loaded message.
     * Dispatches 'prepend-messages' with the new messages so JS can insert
     * them into the DOM without triggering a full Livewire re-render (which
     * would scroll the window back to bottom).
     */
    public function loadOlderMessages(): void
    {
        if (! $this->selectedConversationId || ! $this->oldestLoadedMsgId) return;

        $authId = auth()->id();

        // Check if user has deleted this conversation before (filter old messages)
        $deletionRecord = DB::table('conversation_user')
            ->where('conversation_id', $this->selectedConversationId)
            ->where('user_id', $authId)
            ->whereNotNull('last_seen_message_id') // ← Check if there was a deletion, regardless of current status
            ->first();

        $olderQuery = Message::withTrashed()
            ->where('conversation_id', $this->selectedConversationId)
            ->where('id', '<', $this->oldestLoadedMsgId);

        // If user had deleted conversation, don't load messages before deletion
        if ($deletionRecord && $deletionRecord->last_seen_message_id) {
            $olderQuery->where('id', '>', $deletionRecord->last_seen_message_id);
        }

        $older = $olderQuery
            ->with(['sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview', 'reactions.user'])
            ->latest('id')
            ->take(50)
            ->get()
            ->reverse()
            ->values();

        if ($older->isEmpty()) {
            $this->hasMoreMessages  = false;
            $this->dispatch('no-more-messages');
            return;
        }

        // Prepend to in-memory messages array
        $this->messages = array_merge($older->all(), $this->messages);

        // Update tracking state
        $wasFirst                = $this->oldestLoadedMsgId;
        $this->oldestLoadedMsgId = $older->first()->id;
        
        $hasMoreQuery = Message::withTrashed()
            ->where('conversation_id', $this->selectedConversationId)
            ->where('id', '<', $this->oldestLoadedMsgId);
        
        // If user had deleted conversation, don't count messages before deletion
        if ($deletionRecord && $deletionRecord->last_seen_message_id) {
            $hasMoreQuery->where('id', '>', $deletionRecord->last_seen_message_id);
        }
        
        $this->hasMoreMessages = $hasMoreQuery->exists();

        // chat.js keeps the message that was on top where it is
        $this->dispatch('prepend-messages', anchorId: $wasFirst, hasMore: $this->hasMoreMessages);
    }

    /*
    |--------------------------------------------------------------------------
    | MESSAGE SEARCH
    |--------------------------------------------------------------------------
    */

    /**
     * Search messages within the currently open conversation.
     * Called via wire:model.live on the search input.
     * Results are plain arrays so Livewire never serializes Eloquent objects.
     */
    public function updatedMsgSearch(): void
    {
        $term = trim($this->msgSearch);

        if (mb_strlen($term) < 2 || ! $this->selectedConversationId) {
            $this->msgSearchResults = [];
            $this->dispatch('msg-search-results', term: '', results: []);
            return;
        }

        $authId = auth()->id();

        // Check if user has deleted this conversation before (to filter old messages)
        $deletionRecord = DB::table('conversation_user')
            ->where('conversation_id', $this->selectedConversationId)
            ->where('user_id', $authId)
            ->whereNotNull('last_seen_message_id')
            ->first();

        $messageQuery = Message::withTrashed()
            ->where('conversation_id', $this->selectedConversationId)
            ->where('type', 'text')
            ->whereNull('deleted_at')
            ->where('body', 'like', '%' . $term . '%');

        // If user had deleted conversation, only search messages AFTER deletion
        if ($deletionRecord && $deletionRecord->last_seen_message_id) {
            $messageQuery->where('id', '>', $deletionRecord->last_seen_message_id);
        }

        $results = $messageQuery
            ->with('sender:id,name,profile_image')
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn($m) => [
                'id'          => $m->id,
                'body'        => $m->body,
                'sender_name' => $m->sender?->name ?? 'Unknown',
                'sender_id'   => $m->sender_id,
                'is_mine'     => $m->sender_id === auth()->id(),
                'avatar_url'  => $m->sender?->profile_image
                    ? \Illuminate\Support\Facades\Storage::url($m->sender->profile_image)
                    : '',
                'avatar_color' => \App\Helpers\AvatarColor::gradient($m->sender_id), // Add avatar color
                // UTC: chat.js shows it in the user's own timezone
                'raw_date'    => $m->created_at->toISOString(),
            ])
            ->values()
            ->all();

        $this->msgSearchResults = $results;
        $this->dispatch('msg-search-results', term: $term, results: $results);
    }

    public function clearMsgSearch(): void
    {
        $this->msgSearch        = '';
        $this->msgSearchResults = [];
    }

    /**
     * Load messages around a specific message ID so JS can scroll to it.
     * Fetches 50 messages ending at the target message.
     */
    public function loadMessageContext(int $messageId): void
    {
        if (! $this->selectedConversationId) return;

        // Verify message belongs to current conversation
        $target = Message::withTrashed()
            ->where('id', $messageId)
            ->where('conversation_id', $this->selectedConversationId)
            ->first();

        if (! $target) return;

        // Messages this user cleared with "Delete chat" must stay hidden
        $clearedUpTo = $this->clearedUpTo($this->selectedConversationId);
        if ($target->id <= $clearedUpTo) return;

        // Load 40 messages up to and including the target, and 20 after it
        $with   = ['sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview', 'reactions.user'];
        $before = Message::withTrashed()
            ->where('conversation_id', $this->selectedConversationId)
            ->where('id', '<=', $messageId)
            ->where('id', '>', $clearedUpTo)
            ->with($with)
            ->latest('id')
            ->take(40)
            ->get()
            ->reverse();
        $after = Message::withTrashed()
            ->where('conversation_id', $this->selectedConversationId)
            ->where('id', '>', $messageId)
            ->with($with)
            ->oldest('id')
            ->take(20)
            ->get();

        $this->messages         = $before->concat($after)->values()->all();
        $this->hasNewerMessages = $this->newerMessagesExist();

        // Keep "load older" in step with what is now on screen, otherwise
        // scrolling up would load messages that are already there.
        $this->oldestLoadedMsgId = $this->messages[0]->id;
        $this->hasMoreMessages   = Message::withTrashed()
            ->where('conversation_id', $this->selectedConversationId)
            ->where('id', '<', $this->oldestLoadedMsgId)
            ->where('id', '>', $clearedUpTo)
            ->exists();
    }

    /*
    |--------------------------------------------------------------------------
    | EMOJI REACTIONS
    |--------------------------------------------------------------------------
    */

    /**
     * Toggle a reaction on a message.
     * If the user already reacted with this emoji → remove it.
     * If not → add it.
     * Then reload the reactions for that message in the in-memory array.
     */
    public function toggleReaction(int $messageId, string $emoji): void
    {
        if (! $this->selectedConversationId) return;
        if ($this->isBlockedConversation($this->selectedConversation)) return;

        // C-6: Verify message belongs to the currently open conversation
        abort_unless(
            Message::where('id', $messageId)
                ->fromPeople()
                ->where('conversation_id', $this->selectedConversationId)
                ->exists(),
            403
        );

        $emoji = mb_substr(trim($emoji), 0, 10); // sanitise length
        if ($emoji === '') return;

        $userId   = auth()->id();
        $existing = MessageReaction::where('message_id', $messageId)
            ->where('user_id', $userId)
            ->where('emoji', $emoji)
            ->first();

        if ($existing) {
            // Same emoji tapped again → toggle off (unreact)
            $existing->delete();
        } else {
            // Different emoji or no reaction yet:
            // Remove any previous reaction by this user on this message (one reaction per user)
            MessageReaction::where('message_id', $messageId)
                ->where('user_id', $userId)
                ->delete();

            MessageReaction::create([
                'message_id' => $messageId,
                'user_id'    => $userId,
                'emoji'      => $emoji,
            ]);
        }

        // Refresh the reactions on the in-memory message
        foreach ($this->messages as $i => $msg) {
            if ($msg->id === $messageId) {
                $updatedReactions = MessageReaction::where('message_id', $messageId)
                    ->with('user:id,name')
                    ->get();

                $this->messages[$i]->setRelation('reactions', $updatedReactions);

                $reactionsPayload = $updatedReactions->map(fn($r) => [
                    'id'        => $r->id,
                    'emoji'     => $r->emoji,
                    'user_id'   => $r->user_id,
                    'user_name' => $r->user->name ?? '',
                ])->values()->toArray();

                // Update the sender's own DOM immediately via a JS event
                // (reactions container uses wire:ignore so Livewire won't morph it)
                $this->dispatch('reactions-updated', messageId: $messageId, reactions: $reactionsPayload);

                // Broadcast to the other participants
                broadcast(new MessageReactionUpdated(
                    $messageId,
                    $this->selectedConversationId,
                    $reactionsPayload
                ))->toOthers();

                break;
            }
        }
    }

    public function openForwardModal(int $messageId): void
    {
        $msg = Message::withTrashed()->fromPeople()->with('sender')->find($messageId);
        if (! $msg || $msg->type === 'poll') return;   // a poll belongs to its group

        abort_unless($this->isParticipant($msg->conversation_id), 403);

        $this->forwardingMessageId    = $messageId;
        $this->showForwardModal       = true;
        $this->forwardSearch          = '';
        $this->forwardExtraText       = '';
        $this->forwardTargets         = [];
        $this->forwardSelectedTarget  = [];
        $this->forwardingMessagePreview = [
            'sender_name'    => $msg->sender->name ?? 'Unknown',
            'sender_initial' => strtoupper(substr($msg->sender->name ?? '?', 0, 1)),
            'body'           => $msg->deleted_at ? '' : ($msg->body ?? ''),
            'type'           => $msg->type ?? 'text',
            'sent_at'        => $msg->created_at->format('n/j/Y g:i A'),
        ];
        // Do NOT call loadForwardTargets() here — list is hidden until user types
    }

    public function closeForwardModal(): void
    {
        $this->showForwardModal         = false;
        $this->forwardingMessageId      = null;
        $this->forwardExtraText         = '';
        $this->forwardingMessagePreview = [];
        $this->forwardSelectedTarget    = [];
        $this->forwardTargets           = [];
        $this->forwardSearch            = '';
    }

    public function updatedForwardSearch(): void
    {
        $this->loadForwardTargets();
    }

    /**
     * Select a conversation as the forward recipient — does NOT send yet.
     */
    public function selectForwardTarget(int $conversationId): void
    {
        foreach ($this->forwardTargets as $target) {
            if ((int) $target['id'] === $conversationId) {
                $this->forwardSelectedTarget = $target;
                break;
            }
        }
        // Clear search + results after selection
        $this->forwardSearch  = '';
        $this->forwardTargets = [];
    }

    /**
     * Remove the currently selected recipient chip.
     */
    public function removeForwardTarget(): void
    {
        $this->forwardSelectedTarget = [];
    }

    /**
     * Builds $forwardTargets as a PLAIN ARRAY so Livewire never tries
     * to serialize Eloquent Collections through array_merge.
     */
    private function loadForwardTargets(): void
    {
        $userId = auth()->id();
        $trimmed = trim($this->forwardSearch);

        // Don't show anything until the user has typed at least 1 character
        if (mb_strlen($trimmed) < 1) {
            $this->forwardTargets = [];
            return;
        }

        $term = '%' . $trimmed . '%';

        $query = Conversation::query()
            ->where('status', 'accepted')
            ->withParticipant($userId)
            ->with(['userOne', 'userTwo']);

        $query->where(function ($q) use ($term, $userId) {
            $q->whereHas('userOne', fn($sq) => $sq->where('id', '!=', $userId)->where('name', 'like', $term))
              ->orWhereHas('userTwo', fn($sq) => $sq->where('id', '!=', $userId)->where('name', 'like', $term))
              ->orWhere(fn ($group) => $group->where('is_group', true)->where('name', 'like', $term))
              ->orSelfChatNamed(auth()->user(), $this->forwardSearch);
        });

        $this->forwardTargets = $query->limit(30)->get()
            ->reject(fn ($conv) => $this->isSendingOff($conv))
            ->take(10)->values()
            ->map(fn ($conv) => [
                'id'            => $conv->id,
                'other_name'    => $conv->chatName(),
                'other_initial' => $conv->chatInitial(),
                'avatar_url'    => $conv->chatPhotoUrl(),
            ])->toArray();
    }

    /**
     * Forward message to a target conversation.
     */
    public function forwardTo(int $targetConversationId): void
    {
        if (! $this->forwardingMessageId) return;

        // Use the explicitly selected target if available, fallback to param
        $convId = !empty($this->forwardSelectedTarget)
            ? (int) $this->forwardSelectedTarget['id']
            : $targetConversationId;

        $authId = auth()->id();

        // C-5: Verify source message belongs to a conversation the user is in
        $original = Message::withTrashed()->fromPeople()->where('type', '!=', 'poll')->findOrFail($this->forwardingMessageId);
        abort_unless(
            Conversation::where('id', $original->conversation_id)
                ->withParticipant($authId)
                ->exists(),
            403
        );

        if ($this->isSendingOff(Conversation::find($convId))) {
            $this->dispatch('drop-send-error', message: "You can't send messages to this chat.");
            return;
        }

        // C-4: Verify target conversation belongs to the user and is accepted
        abort_unless(
            Conversation::where('id', $convId)
                ->where('status', 'accepted')
                ->withParticipant($authId)
                ->exists(),
            403
        );

        $extraText = trim($this->forwardExtraText);

        // Single message: optional text in body, original file forwarded
        $newMessage = Message::create([
            'conversation_id'   => $convId,
            'sender_id'         => auth()->id(),
            'body'              => $extraText ?: ($original->deleted_at ? null : $original->body),
            'body_format'       => $extraText || $original->deleted_at ? null : $original->body_format,
            'type'              => $original->deleted_at ? 'text' : $original->type,
            'file_path'         => $original->deleted_at ? null : $original->file_path,
            'file_name'         => $original->deleted_at ? null : $original->file_name,
            'duration'          => $original->deleted_at ? null : $original->duration,
            'voice_text'        => $original->deleted_at ? null : $original->voice_text,
            'forwarded_from_id' => $original->id,
        ]);

        $newMessage->load('sender', 'forwardedFrom.sender');

        $conv = Conversation::findOrFail($convId);
        $conv->update(['last_message_at' => now()]);
        $this->restoreForRecipient($conv);
        MessageSent::announce($newMessage);

        if ((int) $convId === (int) $this->selectedConversationId) {
            $this->addOwnMessage($newMessage);
        }

        $this->loadConversations();
        $this->closeForwardModal();
    }

    /**
     * Forward a specific message directly to a conversation by drag-and-drop.
     * No modal — called directly from JS when user drops a message bubble onto a sidebar conv.
     */
    public function forwardMessageDirect(int $messageId, int $targetConversationId): void
    {
        $authId = auth()->id();

        $original = Message::withTrashed()->fromPeople()->where('type', '!=', 'poll')->find($messageId);
        if (! $original) return;

        // Verify source conversation access
        abort_unless(
            Conversation::where('id', $original->conversation_id)
                ->withParticipant($authId)
                ->exists(),
            403
        );

        // Verify target conversation access
        $targetConv = Conversation::where('id', $targetConversationId)
            ->where('status', 'accepted')
            ->withParticipant($authId)
            ->first();

        if (! $targetConv) {
            $this->dispatch('drop-send-error', message: 'Conversation not found.');
            return;
        }

        if ($this->isSendingOff($targetConv)) {
            $this->dispatch('drop-send-error', message: "You can't send messages to this chat.");
            return;
        }

        $newMessage = Message::create([
            'conversation_id'   => $targetConv->id,
            'sender_id'         => $authId,
            'body'              => $original->deleted_at ? '' : ($original->body ?? ''),
            'body_format'       => $original->deleted_at ? null : $original->body_format,
            'type'              => $original->deleted_at ? 'text' : $original->type,
            'file_path'         => $original->deleted_at ? null : $original->file_path,
            'file_name'         => $original->deleted_at ? null : $original->file_name,
            'duration'          => $original->deleted_at ? null : $original->duration,
            'voice_text'        => $original->deleted_at ? null : $original->voice_text,
            'forwarded_from_id' => $original->id,
        ]);

        $newMessage->load('sender', 'forwardedFrom.sender');
        $targetConv->update(['last_message_at' => now()]);

        $this->restoreForRecipient($targetConv);

        if ((int) $targetConv->id === (int) $this->selectedConversationId) {
            $this->addOwnMessage($newMessage);
            $this->dispatch('message-sent');
        }

        $this->loadConversations();
        MessageSent::announce($newMessage);

        $this->dispatch('drop-send-success',
            conversationId: $targetConv->id,
            fileName: $original->type !== 'text' ? ($original->fileName() ?? '') : '',
            fileType: $original->type
        );
    }

    /*
    |--------------------------------------------------------------------------
    | REPLY TO MESSAGE
    |--------------------------------------------------------------------------
    */

    /**
     * Set the reply context. Called from Blade via wire:click="setReply(id)".
     * Builds a plain-array preview so Blade can render the strip above the input.
     */
    public function setReply(int $messageId): void
    {
        // Verify the message belongs to the currently open conversation.
        $message = Message::withTrashed()
            ->fromPeople()
            ->with('sender')
            ->where('conversation_id', $this->selectedConversationId)
            ->find($messageId);

        if (! $message) return;

        $this->replyingToMessageId = $messageId;
        $this->replyingToPreview   = [
            'id'          => $message->id,
            'sender_name' => $message->sender?->name ?? 'Unknown',
            'type'        => $message->type,
            // Show a sensible label even for deleted / media messages
            'body'        => $message->deleted_at
                ? 'This message was deleted'
                : match ($message->type) {
                    'image' => '📷 Image',
                    'voice' => '🎤 Voice message (' . $message->durationLabel() . ')',
                    'file'  => '📎 ' . $message->fileName(),
                    'poll'  => '📊 ' . \Illuminate\Support\Str::limit($message->body, 80),
                    default => \Illuminate\Support\Str::limit($message->body, 80),
                },
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | PINNED MESSAGES — up to three in a chat, shared by everyone in it
    |--------------------------------------------------------------------------
    */

    /** Pin a message of the open chat. A full chat keeps its pins: nobody's pin is replaced. */
    public function pinMessage(int $messageId): void
    {
        $conversationId = $this->selectedConversationId;
        if (! $conversationId || ! $this->isParticipant($conversationId)) return;

        $result = DB::transaction(function () use ($conversationId, $messageId) {
            // Locked, so two people pinning at once can't go over the limit
            $chat    = Conversation::where('status', 'accepted')->lockForUpdate()->find($conversationId);
            $visible = Message::where('conversation_id', $conversationId)->where('id', '>', $this->clearedUpTo($conversationId));
            $message = $chat ? (clone $visible)->fromPeople()->whereNull('pinned_at')->find($messageId) : null;
            if (! $message) return null;   // gone, cleared by me, or pinned already

            if ((clone $visible)->whereNotNull('pinned_at')->count() >= Message::MAX_PINS) return 'full';

            Message::whereKey($message->id)->update(['pinned_at' => now(), 'pinned_by' => auth()->id()]);
            return 'pinned';
        });

        if ($result === 'full') {
            $this->dispatch('drop-send-error', message: 'This chat already has ' . Message::MAX_PINS . ' pinned messages. Unpin one first.');
        }
        if ($result === 'pinned') broadcast(new MessagePinned($conversationId))->toOthers();
    }

    public function unpinMessage(int $messageId): void
    {
        $conversationId = $this->selectedConversationId;
        if (! $conversationId || ! $this->isParticipant($conversationId)) return;

        $unpinned = Message::where('conversation_id', $conversationId)->whereKey($messageId)->whereNotNull('pinned_at')
            ->update(['pinned_at' => null, 'pinned_by' => null]);

        if ($unpinned) broadcast(new MessagePinned($conversationId))->toOthers();
    }

    /** Called from JS when the other person pins or unpins: re-renders the banner. */
    public function refreshPin(): void
    {
    }

    /**
     * The open chat's pinned messages for the banner, the newest pin first.
     * Read fresh on every render, so a pin from the other person shows up.
     */
    #[Computed]
    public function pins(): array
    {
        if (! $this->selectedConversationId) return [];

        // Not shown for messages this user cleared with "Delete chat"
        return Message::where('conversation_id', $this->selectedConversationId)
            ->whereNotNull('pinned_at')
            ->where('id', '>', $this->clearedUpTo($this->selectedConversationId))
            ->with('sender:id,name', 'pinner:id,name')
            ->orderByDesc('pinned_at')->orderByDesc('id')
            ->get()
            ->map(fn (Message $message) => [
                'id'     => $message->id,
                'sender' => $message->sender?->name ?? 'Unknown',
                'by'     => $message->pinned_by === auth()->id() ? 'you' : $message->pinner?->name,
                'body'   => match ($message->type) {
                    'image' => '📷 Photo',
                    'voice' => '🎤 Voice message (' . $message->durationLabel() . ')',
                    'file'  => '📎 ' . $message->fileName(),
                    'poll'  => '📊 ' . \Illuminate\Support\Str::limit($message->body, 120),
                    default => \Illuminate\Support\Str::limit($message->body, 120),
                },
            ])->all();
    }

    /**
     * Cancel / dismiss the reply context.
     * Called from the ✕ button in the reply preview strip, or after sending.
     */
    public function cancelReply(): void
    {
        $this->replyingToMessageId = null;
        $this->replyingToPreview   = [];
    }

    /*
    |--------------------------------------------------------------------------
    | TYPING
    |--------------------------------------------------------------------------
    */

    public function broadcastTyping(bool $isTyping): void
    {
        $this->skipRenderIfAlone();
        if (! $this->selectedConversation || $this->selectedConversation->isSelf()) return;
        if ($this->isSendingOff($this->selectedConversation)) return;

        $avatarColor = \App\Helpers\AvatarColor::gradient(auth()->id());

        broadcast(new UserTyping(
            $this->selectedConversation->id,
            auth()->id(),
            auth()->user()->name,
            auth()->user()->profile_image
                ? \Illuminate\Support\Facades\Storage::url(auth()->user()->profile_image)
                : '',
            $avatarColor, // Add avatar color
            $isTyping,
            $this->selectedConversation->recipientIds(auth()->id()),
        ))->toOthers();
    }

    /*
    |--------------------------------------------------------------------------
    | SIDEBAR TOGGLES
    |--------------------------------------------------------------------------
    */

    /**
     * Called when the user taps the mobile back button.
     * Sets activeScreen to 'empty' so incoming messages are NOT marked as read
     * until the user actually re-opens the conversation.
     */
    public function closeChatView(): void
    {
        $this->activeScreen = 'empty';
    }

    /*
    |--------------------------------------------------------------------------
    | ANNOUNCEMENTS — admins post to everyone; everyone reads
    |--------------------------------------------------------------------------
    */

    private function loadUnreadAnnouncements(): void
    {
        $this->unreadAnnouncements = Announcement::unreadBy(auth()->user())->count();
    }

    /** Everything up to the newest announcement counts as read. */
    private function markAnnouncementsRead(): void
    {
        $newest = Announcement::max('id');
        if ($newest) {
            auth()->user()->forceFill(['last_read_announcement_id' => $newest])->saveQuietly();
        }
        $this->unreadAnnouncements = 0;
    }

    #[Computed]
    public function announcements(): array
    {
        return Announcement::with('author')->latest('id')->take(100)->get()->all();
    }

    public function openAnnouncements(): void
    {
        $this->selectedConversation = null;
        $this->activeScreen         = 'announcements';
        $this->markAnnouncementsRead();
    }

    /** Called from JS when an announcement is posted or removed. */
    public function refreshAnnouncements(): void
    {
        unset($this->announcements);

        if ($this->activeScreen === 'announcements') {
            $this->markAnnouncementsRead();
        } else {
            $this->loadUnreadAnnouncements();
        }
    }

    public function postAnnouncement(): void
    {
        if (! auth()->user()->is_admin) return;

        $this->validate(
            ['announcementBody' => 'required|string|max:2000'],
            ['announcementBody.required' => 'Write something to announce.',
             'announcementBody.max'      => 'Keep it under 2000 characters.']
        );

        $announcement = Announcement::create([
            'user_id' => auth()->id(),
            'body'    => trim($this->announcementBody),
        ]);
        AdminActivity::record('announcement.posted', null, ['text' => Str::limit($announcement->body, 200)]);

        $this->announcementBody = '';
        unset($this->announcements);
        $this->markAnnouncementsRead();

        broadcast(new AnnouncementsChanged('posted', $announcement))->toOthers();
    }

    public function deleteAnnouncement(int $announcementId): void
    {
        if (! auth()->user()->is_admin) return;

        $announcement = Announcement::find($announcementId);
        if (! $announcement) return;

        $announcement->delete();
        AdminActivity::record('announcement.deleted', $announcement->author, ['text' => Str::limit($announcement->body, 200)]);
        unset($this->announcements);

        broadcast(new AnnouncementsChanged('removed', $announcement))->toOthers();
    }

    /*
    |--------------------------------------------------------------------------
    | STARRED MESSAGES — private bookmarks, one list across all chats
    |--------------------------------------------------------------------------
    */

    /** Star or unstar a message in one of this user's chats. */
    public function toggleStar(int $messageId): void
    {
        $authId  = auth()->id();
        $message = Message::fromPeople()->find($messageId); // deleted messages cannot be starred
        if (! $message || ! $this->isParticipant($message->conversation_id)) return;
        if ($message->id <= $this->clearedUpTo($message->conversation_id)) return;

        $existing = DB::table('starred_messages')
            ->where('user_id', $authId)->where('message_id', $messageId);

        if ($existing->exists()) {
            $existing->delete();
        } else {
            DB::table('starred_messages')->insert([
                'user_id' => $authId, 'message_id' => $messageId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        unset($this->starredInChat, $this->starredMessages);
    }

    /** Ids of the messages this user starred in the open chat. */
    #[Computed]
    public function starredInChat(): array
    {
        if (! $this->selectedConversationId) return [];

        return DB::table('starred_messages')
            ->join('messages', 'messages.id', '=', 'starred_messages.message_id')
            ->where('starred_messages.user_id', auth()->id())
            ->where('messages.conversation_id', $this->selectedConversationId)
            ->pluck('messages.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Everything this user starred, newest star first. */
    #[Computed]
    public function starredMessages(): array
    {
        $authId = auth()->id();

        return Message::query()
            ->join('starred_messages', 'starred_messages.message_id', '=', 'messages.id')
            ->where('starred_messages.user_id', $authId)
            ->whereHas('conversation', fn ($q) => $q->withParticipant($authId))
            ->notClearedBy($authId)                 // hidden after "Delete chat"
            ->with(['sender:id,name', 'conversation.userOne:id,name', 'conversation.userTwo:id,name'])
            ->orderByDesc('starred_messages.created_at')
            ->select('messages.*', 'starred_messages.created_at as starred_at')
            ->take(200)
            ->get()
            ->all();
    }

    public function openStarred(): void
    {
        unset($this->starredMessages);
        $this->selectedConversation = null;
        $this->activeScreen         = 'starred';
    }

    /*
    |--------------------------------------------------------------------------
    | BLOCKING — a block stops messages, reactions, typing and new requests
    | both ways. The chat history stays; only the blocker can lift it.
    |--------------------------------------------------------------------------
    */

    public function blockUser(int $userId): void
    {
        $authId = auth()->id();
        if ($userId === $authId || ! User::whereKey($userId)->exists()) return;

        DB::table('user_blocks')->insertOrIgnore([
            'blocker_id' => $authId, 'blocked_id' => $userId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->afterBlockChange($userId);
    }

    public function unblockUser(int $userId): void
    {
        DB::table('user_blocks')
            ->where('blocker_id', auth()->id())->where('blocked_id', $userId)
            ->delete();

        $this->afterBlockChange($userId);
    }

    /** Unblocked from the profile panel. */
    #[On('blocks-changed')]
    public function blocksChanged(): void
    {
        $this->loadBlockedUserIds();
        $this->loadPendingRequests();
        unset($this->blockState);
    }

    /**
     * 'by-me' when this user blocked the person in the open chat,
     * 'by-them' when that person blocked this user, otherwise null.
     */
    #[Computed]
    public function blockState(): ?string
    {
        if (! $this->selectedConversation || $this->selectedConversation->is_group) return null;

        $authId  = auth()->id();
        $otherId = $this->selectedConversation->user_one_id === $authId
            ? $this->selectedConversation->user_two_id
            : $this->selectedConversation->user_one_id;

        $blockers = DB::table('user_blocks')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('blocker_id', $authId)->where('blocked_id', $otherId))
                ->orWhere(fn ($q) => $q->where('blocker_id', $otherId)->where('blocked_id', $authId)))
            ->pluck('blocker_id')
            ->map(fn ($id) => (int) $id);

        if ($blockers->contains($authId))  return 'by-me';
        if ($blockers->contains($otherId)) return 'by-them';
        return null;
    }

    private function loadBlockedUserIds(): void
    {
        $this->blockedUserIds = DB::table('user_blocks')
            ->where('blocker_id', auth()->id())
            ->pluck('blocked_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function afterBlockChange(int $otherUserId): void
    {
        $this->loadBlockedUserIds();
        $this->loadPendingRequests();
        unset($this->blockState);

        // Let the other person's open chat update (message box, typing)
        $conversation = $this->findConversationBetween(auth()->id(), $otherUserId);
        if ($conversation) $this->broadcastConversationUpdate($conversation, $otherUserId);

        // Keep the profile panel's blocked list in step
        $this->dispatch('blocked-list-changed');
    }

    /** True when either person in the conversation blocked the other. */
    /** True when this user can't send here: a block, or a group where only admins can. */
    private function isSendingOff(?Conversation $conversation): bool
    {
        return $this->isBlockedConversation($conversation)
            || ($conversation && ! $conversation->canSend(auth()->id()));
    }

    private function isBlockedConversation(?Conversation $conversation): bool
    {
        if (! $conversation || $conversation->is_group) return false;   // a block is between two people
        return User::blockedBetween($conversation->user_one_id, $conversation->user_two_id);
    }

    /*
    |--------------------------------------------------------------------------
    | DRAFTS — what was typed but not sent, per chat, saved in the database
    |--------------------------------------------------------------------------
    */

    /** Called from the browser shortly after typing stops in the open chat. */
    /**
     * Ask the page to fetch the card for the message's first link as its own
     * request (see LinkPreviewController), so sending never waits for another
     * website. Also sent when an edit removed the link, to clear the card.
     */
    private function queueLinkPreview(Message $message): void
    {
        if (! LinkPreviewFetcher::firstUrl($message->body) && ! $message->link_preview_id) return;

        $this->dispatch('link-preview-needed', messageId: $message->id);
    }

    /** A link card arrived for a message in the open chat: reload that message. */
    public function refreshLinkPreview(int $messageId): void
    {
        foreach ($this->messages as $i => $msg) {
            if ($msg->id !== $messageId) continue;

            $fresh = Message::withTrashed()
                ->with(['sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview', 'reactions.user'])
                ->where('conversation_id', $this->selectedConversationId)
                ->find($messageId);
            if ($fresh) $this->messages[$i] = $fresh;
            return;
        }
        $this->skipRender();   // not on screen: nothing to redraw
    }

    /**
     * Open "Message info" for one of my own messages in the open chat:
     * when it was sent, delivered (reached their device) and read.
     */
    public function showMessageInfo(int $messageId): void
    {
        $this->messageInfo = [];
        if (! $this->selectedConversationId || $this->selectedConversation?->isSelf()) return;   // nobody else to read it

        $msg = Message::where('conversation_id', $this->selectedConversationId)
            ->where('sender_id', auth()->id())
            ->where('id', '>', $this->clearedUpTo($this->selectedConversationId))
            ->find($messageId);
        if (! $msg) return;

        $preview = match ($msg->type) {
            'image' => '📷 Photo',
            'voice' => '🎤 Voice message (' . $msg->durationLabel() . ')',
            'file'  => '📎 ' . ($msg->fileName() ?? 'File'),
            'poll'  => '📊 ' . \Illuminate\Support\Str::limit((string) $msg->body, 160),
            default => \Illuminate\Support\Str::limit((string) $msg->body, 160),
        };

        if ($this->selectedConversation->is_group) {
            $this->messageInfo = [
                'id'      => $msg->id,
                'preview' => $preview,
                'sent'    => $this->infoTime($msg->created_at),
                'edited'  => $this->infoTime($msg->edited_at),
                'group'   => $this->groupMessageInfo($msg),
            ];
            return;
        }

        $read = $msg->deliveryStatus() === 'read' ? $msg->read_at : null;

        $this->messageInfo = [
            'id'        => $msg->id,
            'preview'   => $preview,
            'sent'      => $this->infoTime($msg->created_at),
            'delivered' => $this->infoTime($msg->delivered_at ?? $read),
            'read'      => $this->infoTime($read),
            // Said for every unread-looking message, so it doesn't hint at which were read
            'receipts_off' => ! $read && ! User::shareReadReceipts(auth()->id(), $this->selectedConversation->otherUser()->id),
            'edited'    => $this->infoTime($msg->edited_at),
        ];
    }

    /** Reload the open panel, e.g. after the other person reads the message. */
    public function refreshMessageInfo(): void
    {
        if (! empty($this->messageInfo['id'])) {
            $this->showMessageInfo((int) $this->messageInfo['id']);
        }
    }

    public function closeMessageInfo(): void
    {
        $this->messageInfo = [];
    }

    /** "Today, 3:45 PM", "Yesterday, 9:02 AM", "18 Dec, 11:30 AM" or "18 Dec 2025, 11:30 AM". */
    private function infoTime($time): ?string
    {
        if (! $time) return null;
        $time = \Illuminate\Support\Carbon::parse($time);

        if ($time->isToday())     return 'Today, ' . $time->format('g:i A');
        if ($time->isTomorrow())  return 'Tomorrow, ' . $time->format('g:i A');
        if ($time->isYesterday()) return 'Yesterday, ' . $time->format('g:i A');
        return $time->format($time->isCurrentYear() ? 'j M, g:i A' : 'j M Y, g:i A');
    }

    /**
     * A sent message has to appear. saveDraft() skips the redraw, and when the
     * browser sends it in the same request as a send (it fires shortly after
     * typing stops, and waits if a request is already running), that would
     * hide the new message. This undoes such a skip and blocks later ones.
     */
    private function mustRender(): void
    {
        \Livewire\store($this)->set('skipRender', false);
        $this->forceRender();
    }

    /**
     * This call changes nothing on the page, so don't draw it again. When other
     * calls came in the same request, theirs has to appear, so it is drawn.
     */
    private function skipRenderIfAlone(): void
    {
        foreach ((array) request()->input('components', []) as $sent) {
            if (! str_contains((string) ($sent['snapshot'] ?? ''), '"id":"' . $this->getId() . '"')) continue;

            $changed = array_diff(array_keys($sent['updates'] ?? []), ['body', 'bodyFormat']);
            if (count($sent['calls'] ?? []) === 1 && ! $changed) $this->skipRender();
            return;
        }
    }

    public function saveDraft(): void
    {
        $this->skipRender();   // don't redraw the page while someone is typing
        if ($this->selectedConversationId) {
            $this->storeDraft($this->selectedConversationId, $this->body, $this->bodyFormat);
        }
    }

    private function storeDraft(int $conversationId, ?string $text, string $format = ''): void
    {
        $text   = trim((string) $text) === '' ? null : mb_substr((string) $text, 0, 10000);
        $format = $text === null ? null : RichText::clean($format, $text);
        $format = $format ? json_encode($format) : null;
        $key    = (string) $conversationId;
        $authId = auth()->id();

        if (($this->draftBodies[$key] ?? null) === $text && ($this->draftFormats[$key] ?? null) === $format) return;   // nothing changed
        if (! $this->isParticipant($conversationId)) return;

        if ($text === null) {
            unset($this->draftBodies[$key], $this->draftFormats[$key]);
            DB::table('conversation_user')
                ->where('conversation_id', $conversationId)->where('user_id', $authId)
                ->update(['draft' => null, 'draft_format' => null]);
        } else {
            $this->draftBodies[$key] = $text;
            if ($format) $this->draftFormats[$key] = $format; else unset($this->draftFormats[$key]);
            DB::table('conversation_user')->updateOrInsert(
                ['conversation_id' => $conversationId, 'user_id' => $authId],
                ['draft' => $text, 'draft_format' => $format, 'updated_at' => now()]
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | PRIVATE HELPERS
    |--------------------------------------------------------------------------
    */

    /** True when the signed-in user is in the conversation (one-to-one or group). */
    private function isParticipant(int $conversationId): bool
    {
        $authId = auth()->id();

        return Conversation::where('id', $conversationId)
            ->withParticipant($authId)
            ->exists();
    }

    private function isGroup(int $conversationId): bool
    {
        return Conversation::whereKey($conversationId)->where('is_group', true)->exists();
    }

    /** Remember how far the signed-in user has read a group. */
    private function setGroupReadUpTo(int $conversationId, int $messageId, bool $tellSenders = true): void
    {
        if ($tellSenders) MessageReceipt::read(auth()->id(), $conversationId, $messageId);

        DB::table('group_members')
            ->where('conversation_id', $conversationId)
            ->where('user_id', auth()->id())
            ->update(['last_read_message_id' => $messageId, 'updated_at' => now()]);
    }

    /** Store a file sent in a chat; a group's files go where only its members can open them. */
    private function storeChatFile(TemporaryUploadedFile $file, Conversation $conversation, ?string $as = null): string
    {
        $folder = Message::folderFor($conversation);
        $disk   = Message::diskFor($folder . '/');

        return $as ? $file->storeAs($folder, $as, $disk) : $file->store($folder, $disk);
    }

    /** ID of the last message the signed-in user cleared with "Delete chat" (0 if none). */
    private function clearedUpTo(int $conversationId): int
    {
        return (int) DB::table('conversation_user')
            ->where('conversation_id', $conversationId)
            ->where('user_id', auth()->id())
            ->value('last_seen_message_id');
    }

    /** Bring the chat back for the other people in it who had deleted it. */
    private function restoreForRecipient(Conversation $conversation): void
    {
        DB::table('conversation_user')
            ->where('conversation_id', $conversation->id)
            ->whereIn('user_id', $conversation->isSelf() ? [auth()->id()] : $conversation->recipientIds(auth()->id()))
            ->where('is_deleted', true)
            ->update(['is_deleted' => false, 'deleted_at' => null]);
    }

    private function findConversationBetween(int $userA, int $userB): ?Conversation
    {
        return Conversation::query()
            ->where(fn($q) => $q->where('user_one_id', $userA)->where('user_two_id', $userB))
            ->orWhere(fn($q) => $q->where('user_one_id', $userB)->where('user_two_id', $userA))
            ->first();
    }

    private function openChat(int $conversationId): void
    {
        $this->activeScreen = 'chat';
        $this->selectConversation($conversationId);
        $this->dispatch('chat-panel-opened');
    }

    private function broadcastConversationUpdate(Conversation $conversation, int ...$userIds): void
    {
        foreach ($userIds as $userId) {
            broadcast(new ConversationUpdated($conversation, $userId));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | RENDER
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        // Everything the lists show, in a few queries instead of a few for each row
        (new EloquentCollection([...$this->favorites, ...$this->conversations, ...$this->archived, ...array_filter([$this->selectedConversation])]))
            ->loadMissing(['userOne', 'userTwo', 'latestMessage.sender', 'latestMessage.forwardedFrom']);
        (new EloquentCollection($this->messages))
            ->loadMissing(['sender', 'forwardedFrom.sender', 'replyTo.sender', 'linkPreview', 'reactions.user']);

        return view('livewire.chat.index');
    }
}

