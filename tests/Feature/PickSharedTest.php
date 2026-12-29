<?php

namespace Tests\Feature;

use App\Events\MessageDeleted;
use App\Events\ThreadChanged;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ThreadReply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Files and Photos tabs: delete several at once. And small things in the open chat. */
class PickSharedTest extends TestCase
{
    use RefreshDatabase;

    private User $asha;
    private User $ravi;
    private Conversation $chat;
    private Conversation $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Event::fake([MessageDeleted::class, ThreadChanged::class]);
        Storage::fake('local');
        Storage::fake('public');

        [$this->asha, $this->ravi] = array_map(
            fn ($name) => User::factory()->create(['name' => $name, 'account_status' => 'active']), ['Asha', 'Ravi']);
        $this->chat  = Conversation::create(['user_one_id' => $this->asha->id, 'user_two_id' => $this->ravi->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $this->group = Conversation::create(['is_group' => true, 'name' => 'Office', 'created_by' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $this->group->members()->attach([$this->asha->id => ['role' => 'admin'], $this->ravi->id => ['role' => 'member']]);
    }

    private function share(Conversation $chat, User $from, string $name, string $type = 'file'): Message
    {
        Storage::disk('public')->put("chat-files/$name", 'x');

        return Message::create(['conversation_id' => $chat->id, 'sender_id' => $from->id, 'type' => $type, 'file_path' => "chat-files/$name", 'file_name' => $name]);
    }

    private function open(User $user, Conversation $chat, string $tab)
    {
        return Livewire::actingAs($user)->test(Chat::class, ['side' => $chat->is_group ? 'groups' : 'chats'])
            ->call('selectConversation', $chat->id)->call('setActiveTab', $tab);
    }

    public function test_several_of_your_own_files_are_deleted_together(): void
    {
        [$one, $two, $keep] = array_map(fn ($n) => $this->share($this->chat, $this->asha, $n), ['one.pdf', 'two.pdf', 'keep.pdf']);
        $photo = $this->share($this->chat, $this->asha, 'photo.png', 'image');

        $this->open($this->asha, $this->chat, 'files')->assertSee('3 files')->assertDontSee('pick-cover')
            ->call('startPicking')->assertSee('pick-cover')
            // A photo is not in this tab, so it stays
            ->set('sharedPicked', [(string) $one->id, (string) $two->id, (string) $photo->id])
            ->call('deletePickedShared')
            ->assertSet('pickingShared', false)->assertSet('sharedPicked', [])
            ->assertSee('1 file')->assertSee('keep.pdf')->assertDontSee('one.pdf');

        $this->assertSoftDeleted($one);
        $this->assertSoftDeleted($two);
        $this->assertNotSoftDeleted($keep);
        $this->assertNotSoftDeleted($photo);
        Storage::disk('public')->assertMissing('chat-files/one.pdf');
        Storage::disk('public')->assertExists('chat-files/keep.pdf');
        Event::assertDispatchedTimes(MessageDeleted::class, 2);
    }

    public function test_you_cannot_delete_what_another_person_sent(): void
    {
        $theirs = $this->share($this->chat, $this->asha, 'theirs.pdf');
        $page   = $this->open($this->ravi, $this->chat, 'files')->assertDontSee('startPicking');
        $page->set('sharedPicked', [(string) $theirs->id])->call('deletePickedShared')->assertForbidden();
        $this->assertNotSoftDeleted($theirs);

        // Nor something from a chat that is not open
        $elsewhere = $this->share($this->group, $this->ravi, 'elsewhere.pdf');
        $this->open($this->ravi, $this->chat, 'files')->set('sharedPicked', [(string) $elsewhere->id, 'x', 'thread-1'])->call('deletePickedShared');
        $this->assertNotSoftDeleted($elsewhere);
    }

    public function test_a_group_admin_deletes_photos_of_others_and_the_group_sees_it(): void
    {
        $a = $this->share($this->group, $this->ravi, 'a.png', 'image');
        $b = $this->share($this->group, $this->ravi, 'b.png', 'image');
        $root  = Message::create(['conversation_id' => $this->group->id, 'sender_id' => $this->asha->id, 'body' => 'Logo?', 'type' => 'text']);
        $reply = ThreadReply::create(['message_id' => $root->id, 'sender_id' => $this->ravi->id, 'body' => '', 'type' => 'image', 'file_path' => 'chat-files/c.png', 'file_name' => 'c.png']);

        $this->open($this->asha, $this->group, 'photos')->assertSee('3 photos')
            ->set('sharedPicked', [(string) $a->id, (string) $b->id, "thread-{$reply->id}"])->call('deletePickedShared')
            ->assertSee('0 photos');

        $this->assertSoftDeleted($a);
        $this->assertSoftDeleted($reply);
        $this->assertNotSoftDeleted($root);
        $this->assertDatabaseHas('messages', ['conversation_id' => $this->group->id, 'type' => 'system', 'body' => 'Asha deleted 3 photos from Ravi']);
        Event::assertDispatched(ThreadChanged::class);
    }

    public function test_a_selection_ends_with_the_tab_or_chat_and_has_a_limit(): void
    {
        $file = $this->share($this->chat, $this->asha, 'one.pdf');
        $page = $this->open($this->asha, $this->chat, 'files')->call('startPicking')->set('sharedPicked', [(string) $file->id]);
        $page->call('setActiveTab', 'photos')->assertSet('pickingShared', false)->assertSet('sharedPicked', []);
        $page->call('setActiveTab', 'files')->call('startPicking')->call('selectConversation', $this->chat->id)->assertSet('pickingShared', false);

        $page->set('sharedPicked', array_map('strval', range(1, 51)))->call('deletePickedShared')->assertDispatched('drop-send-error');
        $this->assertNotSoftDeleted($file);
    }

    public function test_a_file_the_sender_deletes_leaves_the_open_tab(): void
    {
        $file = $this->share($this->chat, $this->asha, 'one.pdf');
        $page = $this->open($this->ravi, $this->chat, 'files')->assertSee('one.pdf');
        $file->removeForEveryone($this->asha->id);
        $page->call('handleRemoteDelete', $file->id)->assertDontSee('one.pdf');
    }

    public function test_no_more_messages_shows_once_all_are_loaded(): void
    {
        foreach (range(1, 60) as $i) Message::create(['conversation_id' => $this->chat->id, 'sender_id' => $this->asha->id, 'body' => "Line $i", 'type' => 'text']);

        $this->open($this->asha, $this->chat, 'chat')->assertDontSee('No more messages')
            ->call('loadOlderMessages')->assertSee('No more messages');
    }

    public function test_edit_mode_has_only_buttons_that_work(): void
    {
        $message = Message::create(['conversation_id' => $this->chat->id, 'sender_id' => $this->asha->id, 'body' => 'Hello', 'type' => 'text']);
        $this->open($this->asha, $this->chat, 'chat')->call('startEdit', $message->id)
            ->assertSee("data-into=\"msg-edit-input-{$message->id}\"", false)
            ->assertDontSee('Insert image')
            // The emoji box had a search that could not find anything
            ->assertDontSee('Search emoji');
    }
}
