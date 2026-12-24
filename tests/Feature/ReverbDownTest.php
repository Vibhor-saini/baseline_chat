<?php

namespace Tests\Feature;

use App\Broadcasting\ReverbBroadcaster;
use App\Livewire\Chat\Index;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Mockery;
use Pusher\ApiErrorException;
use Pusher\Pusher;
use Tests\TestCase;

class ReverbDownTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // A real driver on a port where nothing listens
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => [
            'driver' => 'reverb', 'key' => 'k', 'secret' => 's', 'app_id' => 'a',
            'options' => ['host' => '127.0.0.1', 'port' => 1, 'scheme' => 'http', 'useTLS' => false],
            'client_options' => ['connect_timeout' => 1],
        ]]);
    }

    private function user(): User
    {
        return User::factory()->create(['account_status' => 'active']);
    }

    public function test_signing_in_and_out_works(): void
    {
        $user = $this->user();
        // Only people with a chat get told about each other
        Conversation::create(['user_one_id' => $user->id, 'user_two_id' => $this->user()->id, 'status' => 'accepted']);
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('chat.index', absolute: false));
        $this->assertAuthenticatedAs($user);
        $this->post('/logout')->assertRedirect();
        $this->assertGuest();
    }

    public function test_messages_are_still_saved(): void
    {
        [$a, $b] = [$this->user(), $this->user()];
        $chat = Conversation::create(['user_one_id' => $a->id, 'user_two_id' => $b->id, 'status' => 'accepted']);
        Message::create(['conversation_id' => $chat->id, 'sender_id' => $b->id, 'body' => 'waiting', 'type' => 'text']);

        Livewire::actingAs($a)->test(Index::class)
            ->call('selectConversation', $chat->id)->assertSee('waiting')
            ->set('body', 'still works')->call('sendMessage')->assertHasNoErrors()->assertSee('still works');
        $this->assertDatabaseHas('messages', ['sender_id' => $a->id, 'body' => 'still works']);
    }

    public function test_it_waits_only_once_and_then_tries_again_later(): void
    {
        Log::spy();
        $pusher = Mockery::mock(Pusher::class);
        $pusher->shouldReceive('trigger')->twice()->andThrow(new ApiErrorException('cURL error 7: refused'));
        $driver = new ReverbBroadcaster($pusher);

        for ($i = 0; $i < 50; $i++) $driver->broadcast(['private-user.1'], 'x');
        $this->travel(11)->seconds();
        $driver->broadcast(['private-user.1'], 'x');

        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_one_refused_update_does_not_stop_the_next(): void
    {
        $pusher = Mockery::mock(Pusher::class);
        $pusher->shouldReceive('trigger')->once()->andThrow(new ApiErrorException('Payload too large'));
        $pusher->shouldReceive('trigger')->once()->andReturn((object) []);
        $driver = new ReverbBroadcaster($pusher);

        $driver->broadcast(['private-user.1'], 'big');
        $driver->broadcast(['private-user.1'], 'small');
    }

    public function test_the_app_uses_this_driver(): void
    {
        $this->assertInstanceOf(ReverbBroadcaster::class, Broadcast::connection('reverb'));
    }
}
