<?php

namespace Tests\Feature;

use App\Livewire\Admin\Dashboard;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\PlatformStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private PlatformStatus $figures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('public');
        Storage::fake('local');
        Cache::flush();
        $this->travelTo(now()->setTime(15, 0));
        $this->figures = new PlatformStatus();
    }

    private function user(array $with = []): User
    {
        return User::factory()->create($with + ['account_status' => 'active']);
    }

    private function job(int $secondsAgo, ?int $reserved = null): void
    {
        $at = now()->timestamp - $secondsAgo;
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0,
            'reserved_at' => $reserved, 'available_at' => $at, 'created_at' => $at]);
    }

    public function test_online_counts_the_same_people_as_the_chat(): void
    {
        $online = [];
        foreach ([now(), now()->subSeconds(110), now()->subSeconds(130), null] as $seen) $online[] = $this->user(['last_seen' => $seen]);
        $this->user(['last_seen' => now(), 'account_status' => 'suspended']);

        $this->assertSame(2, $this->figures->onlineCount());
        $this->assertCount(2, array_filter($online, fn ($u) => $u->fresh()->isOnline()));
    }

    public function test_online_follows_the_live_list_when_reverb_answers(): void
    {
        $connected = $this->user(['last_seen' => now()->subHour()]);            // tab in the background
        $this->user(['last_seen' => now()]);                                    // just signed out
        $this->user(['last_seen' => now(), 'show_last_seen' => false]);         // hides the green dot
        $this->user(['last_seen' => now()->subHour(), 'show_last_seen' => false]);
        $gone = $this->user(['account_status' => 'suspended']);

        $list = new \ReflectionProperty(PlatformStatus::class, 'connected');
        $list->setValue($this->figures, [$connected->id, $gone->id]);
        $this->assertSame(2, $this->figures->onlineCount());

        $list->setValue($this->figures, []);
        $this->assertSame(1, $this->figures->onlineCount());

        $this->actingAs($this->user(['last_seen' => null]));
        $this->assertSame(2, $this->figures->onlineCount());
    }

    public function test_messages_today_leaves_out_old_deleted_and_activity_lines(): void
    {
        [$a, $b] = [$this->user(), $this->user()];
        $chat = Conversation::create(['user_one_id' => $a->id, 'user_two_id' => $b->id, 'status' => 'accepted']);
        $send = fn (string $type, $at) => tap(Message::create(['conversation_id' => $chat->id, 'sender_id' => $a->id, 'body' => 'x', 'type' => $type]),
            fn ($m) => $m->forceFill(['created_at' => $at])->save());

        $send('text', now());
        $send('image', today());
        $send('text', today()->subSecond());
        $send('system', now());
        $send('text', now())->delete();

        $this->assertSame(2, $this->figures->messagesToday());
    }

    public function test_storage_adds_both_folders_without_half_finished_uploads(): void
    {
        $this->assertSame('0 B', $this->figures->storageUsed());
        Storage::disk('public')->put('chat-files/a.bin', str_repeat('x', 1024 * 1024));
        Storage::disk('local')->put('group-files/b.bin', str_repeat('x', 512 * 1024));
        Storage::disk('local')->put('livewire-tmp/c.bin', str_repeat('x', 900 * 1024));

        $this->travel(61)->seconds();
        $this->assertSame('1.5 MB', $this->figures->storageUsed());
    }

    public function test_background_jobs(): void
    {
        config(['queue.default' => 'database']);
        $this->job(-600);   // for later
        $this->assertSame('Nothing waiting', $this->figures->jobs()['text']);

        $this->job(5);
        $this->assertSame(['1 in progress', 'amber'], array_slice(array_values($this->figures->jobs()), 0, 2));

        $this->job(300);
        $this->assertSame(['2 waiting', 'red'], array_slice(array_values($this->figures->jobs()), 0, 2));

        DB::table('failed_jobs')->insert(['uuid' => 'u', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x']);
        $this->assertSame('1 failed', $this->figures->jobs()['text']);
    }

    public function test_realtime_says_when_reverb_is_not_there(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => [
            'key' => 'k', 'secret' => 's', 'app_id' => 'a',
            'options' => ['host' => '127.0.0.1', 'port' => 1, 'scheme' => 'http', 'useTLS' => false],
        ]]);
        $this->assertSame('Not running', $this->figures->realtime()['text']);

        config(['broadcasting.default' => 'log']);
        $this->assertSame(['Turned off', 'red'], [$this->figures->realtime()['text'], $this->figures->realtime()['tone']]);
    }

    public function test_the_page_shows_the_figures_and_stays_admin_only(): void
    {
        $this->mock(PlatformStatus::class, function ($mock) {
            $mock->shouldReceive('onlineCount')->andReturn(7);
            $mock->shouldReceive('messagesToday')->andReturn(1234);
            $mock->shouldReceive('storageUsed')->andReturn('8.4 MB');
            $mock->shouldReceive('jobs')->andReturn(['text' => 'Nothing waiting', 'tone' => 'green', 'help' => null]);
            $mock->shouldReceive('realtime')->andReturn(['text' => 'Not running', 'tone' => 'red', 'help' => 'Start it']);
        });

        Livewire::actingAs($this->user(['is_admin' => true]))->test(Dashboard::class)
            ->assertSeeInOrder(['Online Now', '7', 'Messages Today', '1,234', '8.4 MB', 'Nothing waiting', 'Start it', 'Not running'])
            ->assertSeeHtml('wire:poll.15s');

        $this->actingAs($this->user(['is_admin' => false]))->get('/dashboard')->assertRedirect(route('chat.index'));
    }
}
