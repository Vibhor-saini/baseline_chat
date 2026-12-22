<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class MultipleFilesTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('public');

        $this->me   = $this->user('Me');
        $this->asha = $this->user('Asha');
        $this->chat = Conversation::create([
            'user_one_id' => $this->me->id, 'user_two_id' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);
    }

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function openChat()
    {
        return Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $this->chat->id);
    }

    /** A real 1×1 PNG, so it is seen as a picture (GD isn't needed). */
    private function png(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
    }

    /** Adds files the way chat.js does: one upload at a time into $incoming. */
    private function add($page, UploadedFile ...$files)
    {
        foreach ($files as $file) $page->set('incoming', $file);
        return $page;
    }

    public function test_several_files_are_sent_as_separate_messages_with_the_text_on_the_first(): void
    {
        $page = $this->add($this->openChat(),
            $this->png('one.png'),
            UploadedFile::fake()->create('report.pdf', 20),
            $this->png('two.png'));

        $page->assertCount('attachments', 3)
            ->assertSee('3 files ready to send')
            ->assertSee('report.pdf')
            ->set('body', 'Trip photos')
            ->call('sendMessage')
            ->assertHasNoErrors()
            ->assertSet('attachments', [])
            ->assertSet('body', '');

        $sent = Message::orderBy('id')->get();
        $this->assertSame(['image', 'file', 'image'], $sent->pluck('type')->all());
        $this->assertSame(['one.png', 'report.pdf', 'two.png'], $sent->pluck('file_name')->all());
        $this->assertSame(['Trip photos', '', ''], $sent->pluck('body')->all());
        foreach ($sent as $m) Storage::disk('public')->assertExists($m->file_path);
    }

    public function test_a_waiting_file_can_be_removed_before_sending(): void
    {
        $page = $this->add($this->openChat(),
            UploadedFile::fake()->create('a.pdf', 5),
            UploadedFile::fake()->create('b.pdf', 5),
            UploadedFile::fake()->create('c.pdf', 5));

        $page->call('removeAttachment', 1)->assertCount('attachments', 2)->call('sendMessage');

        $this->assertSame(['a.pdf', 'c.pdf'], Message::orderBy('id')->pluck('file_name')->all());
    }

    public function test_a_bad_file_is_left_out_and_the_good_ones_stay(): void
    {
        $page = $this->add($this->openChat(),
            UploadedFile::fake()->create('ok.pdf', 5),
            UploadedFile::fake()->create('virus.exe', 5),
            UploadedFile::fake()->create('huge.pdf', 6000));

        $page->assertCount('attachments', 1)
            ->assertSee('virus.exe: That file type')
            ->assertSee('huge.pdf: That file is too big');
    }

    public function test_no_more_than_ten_files_wait_at_once(): void
    {
        $page = $this->openChat();
        for ($i = 1; $i <= 11; $i++) $this->add($page, UploadedFile::fake()->create("f$i.txt", 1));

        $page->assertCount('attachments', 10)->assertSee('up to 10 files at a time');

        // Even a list changed in the browser is refused
        $page->set('attachments', array_fill(0, 11, UploadedFile::fake()->create('x.txt', 1)))
            ->call('sendMessage')->assertHasErrors('attachments');
        $this->assertSame(0, Message::count());
    }

    public function test_the_reply_goes_with_the_first_file_only(): void
    {
        $quoted = Message::create(['conversation_id' => $this->chat->id, 'sender_id' => $this->asha->id, 'type' => 'text', 'body' => 'Send the docs']);

        $page = $this->openChat()->call('setReply', $quoted->id);
        $this->add($page, UploadedFile::fake()->create('a.pdf', 5), UploadedFile::fake()->create('b.pdf', 5))
            ->call('sendMessage');

        $this->assertSame([null, $quoted->id, null], Message::orderBy('id')->pluck('reply_to_id')->all());
    }

    public function test_text_alone_still_sends_one_message(): void
    {
        $this->openChat()->set('body', 'Just text')->call('sendMessage');

        $this->assertSame(1, Message::count());
        $this->assertSame('text', Message::first()->type);
    }
}
