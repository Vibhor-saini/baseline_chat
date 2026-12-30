<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Models\ChatFolder;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class ChatFolderTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;
    private Conversation $withAsha;
    private Conversation $withRavi;
    private Conversation $office;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        [$this->me, $this->asha, $ravi] = array_map(fn ($name) => User::factory()->create(['name' => $name, 'account_status' => 'active']), ['Me', 'Asha', 'Ravi']);
        $this->withAsha = $this->chat($this->asha);
        $this->withRavi = $this->chat($ravi);
        $this->office   = Conversation::create(['is_group' => true, 'name' => 'Office', 'created_by' => $this->me->id, 'status' => 'accepted', 'last_message_at' => now()->addMinute()]);
        $this->office->members()->attach([$this->me->id => ['role' => 'admin'], $this->asha->id => ['role' => 'member']]);
    }

    private function chat(User $other): Conversation
    {
        $c = Conversation::create(['user_one_id' => $this->me->id, 'user_two_id' => $other->id, 'status' => 'accepted', 'last_message_at' => now()]);
        Message::create(['conversation_id' => $c->id, 'sender_id' => $other->id, 'body' => 'hi', 'type' => 'text']);
        return $c;
    }

    private function page(?User $user = null)
    {
        return Livewire::actingAs($user ?? $this->me)->test(Chat::class);
    }

    private function ids($page, string $list = 'conversations'): array
    {
        return array_map(fn ($c) => $c->id, $page->get($list));
    }

    private function folder(string $name, array $chats, ?User $user = null): ChatFolder
    {
        $this->page($user)->call('newFolder')->set('folderName', $name)
            ->set('folderChats', array_map(fn ($c) => (string) $c->id, $chats))->call('saveFolder')->assertHasNoErrors();

        return ChatFolder::latest('id')->first();
    }

    public function test_a_folder_shows_only_its_chats_and_groups_and_they_stay_in_the_normal_list(): void
    {
        $this->folder('Clients', [$this->withAsha, $this->office]);
        $clients = ChatFolder::sole();

        $page = $this->page()->assertSee('Clients');
        $this->assertContains($this->withAsha->id, $this->ids($page));

        $page->call('showFolder', $clients->id);
        $this->assertSame([$this->office->id, $this->withAsha->id], $this->ids($page));
        $this->assertSame([$clients->id => 1], $page->get('folderNew'));   // Asha's "hi"

        // A favourite is in the same list there, and the group opens without leaving the folder
        $page->call('toggleFavorite', $this->withAsha->id)->call('selectConversation', $this->office->id);
        $this->assertSame([$this->office->id, $this->withAsha->id], $this->ids($page));
        $this->assertSame([], $page->get('favorites'));

        // A chat from outside leaves it, a search looks everywhere
        $page->set('conversationSearch', 'Ravi');
        $this->assertSame([$this->withRavi->id], $this->ids($page));
        $page->call('selectConversation', $this->withRavi->id)->assertSet('openFolder', null)->assertSet('side', 'chats');
    }

    public function test_a_chat_can_be_in_several_folders_and_is_taken_out_of_one(): void
    {
        $clients = $this->folder('Clients', [$this->withAsha]);
        $team    = $this->folder('Team', [$this->withAsha]);
        $third   = $this->folder('Third', []);

        $page = $this->page()->call('addToFolder', $this->withAsha->id, $third->id)->call('addToFolder', $this->withAsha->id, $third->id);
        $this->assertSame([$this->withAsha->id => [$clients->id, $team->id, $third->id]], $page->get('folderOf'));
        $this->assertSame([$clients->id => 1, $team->id => 1, $third->id => 1], $page->get('folderNew'));
        foreach ([$clients, $team, $third] as $folder) {
            $this->assertSame([$this->withAsha->id], $this->ids($page->call('showFolder', $folder->id)));
        }

        $page->call('takeOutOfFolder', $this->withAsha->id, $team->id)->call('showFolder', $team->id)->assertSee('This folder is empty');
        $this->assertSame([$this->withAsha->id => [$clients->id, $third->id]], $page->get('folderOf'));

        // "New folder" in the menu starts with that chat
        $page->call('newFolder', $this->withRavi->id)->assertSet('folderChats', [(string) $this->withRavi->id]);
    }

    public function test_muted_and_archived_chats_do_not_count_as_new(): void
    {
        $this->folder('Clients', [$this->withAsha, $this->withRavi]);

        $page = $this->page()->call('muteConversation', $this->withAsha->id, '8h')->call('archiveConversation', $this->withRavi->id);
        $this->assertSame([], $page->get('folderNew'));

        $page->call('showFolder', ChatFolder::sole()->id);
        $this->assertSame([$this->withAsha->id], $this->ids($page));
        $this->assertSame([$this->withRavi->id], $this->ids($page, 'archived'));
    }

    public function test_changing_and_deleting_a_folder_keeps_the_chats(): void
    {
        $clients = $this->folder('Clients', [$this->withAsha]);

        $page = $this->page()->call('editFolder', $clients->id)
            ->assertSet('folderName', 'Clients')->assertSet('folderChats', [(string) $this->withAsha->id])
            ->set('folderName', '  Big   clients ')->set('folderChats', [(string) $this->withRavi->id])->call('saveFolder');
        $this->assertSame('Big clients', $clients->fresh()->name);
        $this->assertSame([$this->withRavi->id => [$clients->id]], $page->get('folderOf'));

        $page->call('editFolder', $clients->id)->call('deleteFolder')->assertSet('openFolder', null);
        $this->assertSame(0, ChatFolder::count());
        $this->assertContains($this->withRavi->id, $this->ids($page));
        $this->assertSame(0, DB::table('chat_folder_items')->count());
    }

    public function test_a_folder_needs_its_own_name_and_there_is_a_limit(): void
    {
        $this->folder('Clients', []);
        foreach (['', '   ', 'clients', str_repeat('a', 31)] as $name) {
            $this->page()->call('newFolder')->set('folderName', $name)->call('saveFolder')->assertHasErrors('folderName');
        }
        for ($i = 1; $i < ChatFolder::MAX_EACH; $i++) ChatFolder::create(['user_id' => $this->me->id, 'name' => "F$i"]);
        $this->page()->call('newFolder')->assertSet('showFolderModal', false)->assertDispatched('drop-send-error');
        $this->page()->set('folderName', 'One more')->call('saveFolder');
        $this->assertSame(ChatFolder::MAX_EACH, ChatFolder::count());
    }

    public function test_folders_are_private_and_only_my_own_chats_go_in(): void
    {
        $mine = $this->folder('Secret clients', [$this->withAsha]);

        $hers = $this->page($this->asha)->assertDontSee('Secret clients')
            ->call('showFolder', $mine->id)->assertSet('openFolder', null)
            ->call('editFolder', $mine->id)->assertSet('showFolderModal', false)
            ->call('takeOutOfFolder', $this->withAsha->id, $mine->id)
            ->call('addToFolder', $this->withAsha->id, $mine->id);
        $this->assertSame([], $hers->get('folderOf'));

        // Asha is not in my chat with Ravi
        $folder = $this->folder('Hers', [$this->withRavi, $this->withAsha], $this->asha);
        $this->page($this->asha)->call('addToFolder', $this->withRavi->id, $folder->id);
        $this->assertSame([$this->withAsha->id], $folder->chats()->pluck('conversations.id')->all());
        $this->assertSame([$this->withAsha->id], $mine->chats()->pluck('conversations.id')->all());
    }

    public function test_a_deleted_chat_leaves_its_folder(): void
    {
        $this->folder('Clients', [$this->withAsha]);
        $page = $this->page()->call('deleteConversation', $this->withAsha->id);
        $this->assertSame([], $page->get('folderOf'));
    }
}
