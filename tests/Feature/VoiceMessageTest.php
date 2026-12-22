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

class VoiceMessageTest extends TestCase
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

    /** A tiny real WAV file (0.1 s of silence), so the server sees an audio type. */
    private function recording(string $name = 'voice-message.wav'): UploadedFile
    {
        $samples = str_repeat("\0\0", 800);
        $wav = 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16)
            . 'data' . pack('V', strlen($samples)) . $samples;

        return UploadedFile::fake()->createWithContent($name, $wav);
    }

    public function test_voice_message_is_saved_with_its_length_and_shown_with_a_player(): void
    {
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->set('voiceNote', $this->recording())
            ->call('sendVoiceNote', 7)
            ->assertHasNoErrors()
            ->assertSet('voiceNote', null)
            ->assertSeeHtml('data-voice-player')
            ->assertSee('0:07');

        $message = Message::latest('id')->first();
        $this->assertSame('voice', $message->type);
        $this->assertSame(7, $message->duration);
        $this->assertSame('0:07', $message->durationLabel());
        Storage::disk('public')->assertExists($message->file_path);
        $this->assertStringEndsWith('.wav', $message->file_path);

        // The other person sees it as a voice message in their chat list
        Livewire::actingAs($this->asha)->test(Chat::class)
            ->assertSee('🎤 Voice message');
    }

    public function test_length_is_kept_between_one_second_and_five_minutes(): void
    {
        $page = Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $this->chat->id);

        $page->set('voiceNote', $this->recording())->call('sendVoiceNote', 99999);
        $this->assertSame(300, Message::latest('id')->first()->duration);

        $page->set('voiceNote', $this->recording())->call('sendVoiceNote', -4);
        $this->assertSame(1, Message::latest('id')->first()->duration);
    }

    public function test_files_that_are_not_audio_are_refused(): void
    {
        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->set('voiceNote', UploadedFile::fake()->createWithContent('report.pdf', "%PDF-1.4\n%fake"))
            ->call('sendVoiceNote', 3)
            ->assertHasErrors('voiceNote')
            ->assertDispatched('drop-send-error');

        $this->assertSame(0, Message::count());
    }

    public function test_no_voice_message_into_a_blocked_or_pending_chat(): void
    {
        $this->me->blockedUsers()->attach($this->asha->id);

        Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->set('voiceNote', $this->recording())
            ->call('sendVoiceNote', 3);

        $this->assertSame(0, Message::count());
    }

    public function test_reply_preview_forward_and_message_info_name_it_a_voice_message(): void
    {
        $page = Livewire::actingAs($this->me)->test(Chat::class)
            ->call('selectConversation', $this->chat->id)
            ->set('voiceNote', $this->recording())
            ->call('sendVoiceNote', 12);
        $voice = Message::latest('id')->first();

        $page->call('setReply', $voice->id)
            ->assertSet('replyingToPreview.body', '🎤 Voice message (0:12)')
            ->call('showMessageInfo', $voice->id)
            ->assertSet('messageInfo.preview', '🎤 Voice message (0:12)');

        // Forwarding keeps the recording and its length
        $ravi = $this->user('Ravi');
        $other = Conversation::create(['user_one_id' => $this->me->id, 'user_two_id' => $ravi->id,
            'status' => 'accepted', 'last_message_at' => now()]);
        $page->call('forwardMessageDirect', $voice->id, $other->id);

        $copy = Message::where('conversation_id', $other->id)->latest('id')->first();
        $this->assertSame('voice', $copy->type);
        $this->assertSame(12, $copy->duration);
        $this->assertSame($voice->file_path, $copy->file_path);
    }
}
