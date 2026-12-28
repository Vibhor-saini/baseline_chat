<?php

namespace Tests\Feature;

use App\Events\ThreadChanged;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ThreadReply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Photos and files in a thread, and changing an answer. */
class ThreadFilesTest extends TestCase
{
    use RefreshDatabase;

    private User $asha;
    private User $ravi;
    private User $out;
    private Conversation $group;
    private Message $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Event::fake([ThreadChanged::class]);
        Storage::fake('local');
        Storage::fake('public');

        [$this->asha, $this->ravi, $this->out] = array_map(
            fn ($name) => User::factory()->create(['name' => $name, 'account_status' => 'active']), ['Asha', 'Ravi', 'Outsider']);
        $this->group = Conversation::create(['is_group' => true, 'name' => 'Office', 'created_by' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $this->group->members()->attach([$this->asha->id => ['role' => 'admin'], $this->ravi->id => ['role' => 'member']]);
        $this->root = Message::create(['conversation_id' => $this->group->id, 'sender_id' => $this->asha->id, 'body' => 'New logo?', 'type' => 'text']);
    }

    private function thread(User $user)
    {
        return Livewire::actingAs($user)->test(Chat::class)->call('selectConversation', $this->group->id)->call('openThread', $this->root->id);
    }

    /** A real 1 × 1 picture: fake()->image() needs PHP's GD, which is not everywhere. */
    private function photo(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    private function withFiles()
    {
        return $this->thread($this->ravi)
            ->set('threadIncoming', $this->photo('logo.png'))
            ->set('threadIncoming', UploadedFile::fake()->create('prices.pdf', 20, 'application/pdf'))
            ->assertCount('threadAttachments', 2)->assertCount('attachments', 0);
    }

    public function test_photos_and_files_are_sent_with_the_text_on_the_first(): void
    {
        $this->withFiles()->call('sendThreadReply', 'Two ideas')->assertReturned(true)
            ->assertCount('threadAttachments', 0)->assertSee('prices.pdf')->assertSee('Two ideas')->assertSee('2 replies');

        $this->assertSame([['image', 'logo.png', 'Two ideas'], ['file', 'prices.pdf', '']],
            ThreadReply::orderBy('id')->get()->map(fn ($r) => [$r->type, $r->file_name, $r->body])->all());
        $this->assertSame(1, Message::count());
        foreach (ThreadReply::all() as $reply) Storage::disk('local')->assertExists($reply->file_path);

        // One notification for both
        Event::assertDispatchedTimes(ThreadChanged::class, 1);
        $this->assertSame('📷 Photo: Two ideas (+1)', Event::dispatched(ThreadChanged::class)[0][0]->broadcastWith()['text']);

        // In the group's Files and Photos, in the lists and in the export too
        $this->thread($this->asha)->call('setActiveTab', 'files')->assertSee('prices.pdf')
            ->call('setActiveTab', 'photos')->assertSee('1 photo');
        Livewire::actingAs($this->asha)->test(Chat::class)->set('find.text', 'prices')->call('openSearch')->set('find.text', 'prices')
            ->assertSee('1 result')->set('find.type', 'image')->set('find.text', '')->assertSee('1 result');
        $this->assertStringContainsString('📎 File: prices.pdf', $this->get(route('chat.export', $this->group->id))->streamedContent());
    }

    public function test_only_the_group_can_open_a_file(): void
    {
        $this->withFiles()->call('sendThreadReply', '');
        $photo = ThreadReply::first();

        $this->actingAs($this->asha)->get($photo->fileUrl())->assertOk();
        $this->actingAs($this->out)->get($photo->fileUrl())->assertNotFound();
        $this->root->delete();
        $this->actingAs($this->asha)->get($photo->fileUrl())->assertOk();   // the thread stays open to read

        $path = $photo->file_path;
        $this->thread($this->ravi)->call('deleteThreadReply', $photo->id);
        Storage::disk('local')->assertMissing($path);
        $this->actingAs($this->asha)->get($photo->fileUrl())->assertNotFound();
    }

    public function test_bad_files_are_refused_and_closing_forgets_the_waiting_ones(): void
    {
        $page = $this->thread($this->ravi)->set('threadIncoming', UploadedFile::fake()->create('run.exe', 5))
            ->assertCount('threadAttachments', 0)->assertHasErrors('threadAttachments')
            ->set('threadIncoming', UploadedFile::fake()->create('a.txt', 1, 'text/plain'))->assertCount('threadAttachments', 1)
            ->call('removeThreadAttachment', 0)->assertCount('threadAttachments', 0)
            ->call('sendThreadReply', ' ')->assertReturned(false);
        $page->set('threadIncoming', $this->photo('b.png'))->call('closeThread')->assertCount('threadAttachments', 0)
            ->set('threadIncoming', $this->photo('late.png'))->assertCount('threadAttachments', 0);
        $this->assertSame(0, ThreadReply::count());
    }

    public function test_people_can_change_their_own_answers(): void
    {
        $page  = $this->thread($this->ravi)->call('sendThreadReply', 'Blue one');
        $reply = ThreadReply::sole();
        $page->call('startThreadEdit', $reply->id)->assertSeeHtml('thread-edit')
            ->call('updateThreadReply', ' ')->assertDispatched('drop-send-error')->assertSet('threadEditId', $reply->id)
            ->call('updateThreadReply', 'Blue one')->assertSet('threadEditId', null)->assertDontSee('(edited)')
            ->call('startThreadEdit', $reply->id)->call('updateThreadReply', ' Green one ')->assertSee('Green one')->assertSee('(edited)');
        $this->assertSame('Green one', $reply->fresh()->body);

        // Not somebody else's, also not as a group admin
        $this->thread($this->asha)->call('startThreadEdit', $reply->id)->assertSet('threadEditId', null)->call('updateThreadReply', 'Mine now');
        $this->assertSame('Green one', $reply->fresh()->body);

        // Not once only admins may write
        $this->actingAs($this->ravi);
        $page->call('startThreadEdit', $reply->id);
        $this->group->forceFill(['admins_only' => true])->save();
        $page->call('updateThreadReply', 'Too late')->assertDispatched('drop-send-error');
        $this->assertSame('Green one', $reply->fresh()->body);
    }

    public function test_the_text_under_a_photo_can_be_changed_or_taken_away(): void
    {
        $page  = $this->withFiles()->call('sendThreadReply', 'Look');
        $photo = ThreadReply::first();
        $page->call('startThreadEdit', $photo->id)->call('updateThreadReply', '');
        $this->assertSame('', $photo->fresh()->body);
        $this->assertNotNull($photo->fresh()->file_path);
    }
}
