<?php

namespace Tests\Feature;

use App\Events\MessagePinned;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class PinMessageTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $friend;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Event::fake([MessagePinned::class]);

        $this->me     = $this->user('Me Myself');
        $this->friend = $this->user('Friend');
        $this->chat   = $this->conversation($this->me, $this->friend);
    }

    private function user(string $name): User
    {
        return User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh();
    }

    private function conversation(User $a, User $b): Conversation
    {
        return Conversation::create([
            'user_one_id' => $a->id, 'user_two_id' => $b->id, 'status' => 'accepted', 'last_message_at' => now(),
        ]);
    }

    private function message(User $from, string $body, ?Conversation $in = null): Message
    {
        return Message::create([
            'conversation_id' => ($in ?? $this->chat)->id, 'sender_id' => $from->id, 'body' => $body, 'type' => 'text',
        ]);
    }

    /** Ids of the pinned messages of the chat, the newest pin first. */
    private function pinned(): array
    {
        return Message::where('conversation_id', $this->chat->id)->whereNotNull('pinned_at')->latest('pinned_at')->pluck('id')->all();
    }

    private function openChat(User $as)
    {
        return Livewire::actingAs($as)->test(Chat::class)->call('selectConversation', $this->chat->id);
    }

    public function test_a_pinned_message_shows_for_both_and_either_can_unpin_it(): void
    {
        $first  = $this->message($this->friend, 'Meeting at 5 pm');
        $second = $this->message($this->me, 'Office address: 12 Park Street');

        $this->openChat($this->me)->call('pinMessage', $first->id)
            ->assertSee('Pinned · Friend');
        $this->assertSame([$first->id], $this->pinned());
        Event::assertDispatched(MessagePinned::class, fn ($e) => $e->conversationId === $this->chat->id);

        // A second pin joins the first one, the newest on top
        $this->travel(1)->minutes();
        $friendPage = $this->openChat($this->friend)->assertSee('Meeting at 5 pm')
            ->call('pinMessage', $second->id)->assertSee('2 pinned');
        $this->assertSame([$second->id, $first->id], $this->pinned());
        $this->assertSame([$second->id, $first->id], array_column($friendPage->instance()->pins, 'id'));
        $this->assertSame($this->friend->id, $second->fresh()->pinned_by);

        $friendPage->call('unpinMessage', $first->id)->call('unpinMessage', $second->id);
        $this->assertSame([], $this->pinned());
        $this->openChat($this->me)->assertDontSee('Pinned ·');
    }

    public function test_cannot_pin_a_message_from_another_chat(): void
    {
        $stranger = $this->user('Stranger');
        $secret   = $this->message($stranger, 'private', $this->conversation($stranger, $this->friend));

        $this->openChat($this->me)->call('pinMessage', $secret->id);
        $this->assertNull($secret->fresh()->pinned_at);

        // Nor unpin one
        $secret->forceFill(['pinned_at' => now()])->save();
        $this->openChat($this->me)->call('unpinMessage', $secret->id);
        $this->assertNotNull($secret->fresh()->pinned_at);
        Event::assertNotDispatched(MessagePinned::class);
    }

    public function test_deleting_the_pinned_message_unpins_it(): void
    {
        $msg = $this->message($this->me, 'pin me');
        $msg->forceFill(['pinned_at' => now(), 'pinned_by' => $this->me->id])->save();

        $this->openChat($this->me)->call('deleteMessage', $msg->id)->assertDontSee('Pinned ·');

        $this->assertSame([], $this->pinned());
        Event::assertDispatched(MessagePinned::class);
    }

    public function test_clearing_the_chat_hides_the_pin_only_for_that_person(): void
    {
        $msg = $this->message($this->friend, 'old pinned');
        $msg->forceFill(['pinned_at' => now(), 'pinned_by' => $this->friend->id])->save();
        DB::table('conversation_user')->insert([
            'conversation_id' => $this->chat->id, 'user_id' => $this->me->id, 'last_seen_message_id' => $msg->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->openChat($this->me)->assertDontSee('Pinned ·')->call('pinMessage', $msg->id);
        $this->assertSame($this->friend->id, $msg->fresh()->pinned_by); // unchanged, not re-pinned by me

        $this->openChat($this->friend)->assertSee('Pinned · Friend');
    }

    public function test_a_chat_holds_three_pins_and_none_is_replaced(): void
    {
        [$a, $b, $c, $d] = array_map(fn ($text) => $this->message($this->friend, $text), ['one', 'two', 'three', 'four']);
        $page = $this->openChat($this->me);
        foreach ([$a, $b, $c] as $message) $page->call('pinMessage', $message->id);
        $page->assertSee('3 pinned')->assertNotDispatched('drop-send-error');

        Event::fake([MessagePinned::class]);
        $page->call('pinMessage', $d->id)->assertDispatched('drop-send-error', message: 'This chat already has 3 pinned messages. Unpin one first.');
        $page->call('pinMessage', $a->id);   // pinned already
        $this->assertNull($d->fresh()->pinned_at);
        Event::assertNotDispatched(MessagePinned::class);

        $page->call('unpinMessage', $b->id)->call('pinMessage', $d->id);
        $this->assertEqualsCanonicalizing([$a->id, $c->id, $d->id], $this->pinned());
        Event::assertDispatchedTimes(MessagePinned::class, 2);
    }

    public function test_the_old_single_pin_is_kept_by_the_migration_and_back(): void
    {
        // On its own database: SQLite can't change these tables inside a test's transaction
        config(['database.connections.pins' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        $before = config('database.default');
        $file   = base_path('database/migrations/2027_01_03_100000_add_secret_polls_and_several_pins.php');

        try {
            $this->artisan('migrate', ['--database' => 'pins', '--force' => true])->run();
            DB::setDefaultConnection('pins');

            $friend = $this->user('Friend');
            $chat   = $this->conversation($this->user('Me'), $friend);
            $old    = $this->message($friend, 'old', $chat);
            $new    = $this->message($friend, 'new', $chat);
            $old->forceFill(['pinned_at' => now()->subDay()])->save();
            $new->forceFill(['pinned_at' => now(), 'pinned_by' => $friend->id])->save();

            (require $file)->down();
            $row = DB::table('conversations')->find($chat->id);
            $this->assertSame([$new->id, $friend->id], [$row->pinned_message_id, $row->pinned_by]);

            (require $file)->up();
            $this->assertSame([$new->id => $friend->id], DB::table('messages')->whereNotNull('pinned_at')->pluck('pinned_by', 'id')->all());
            $this->assertSame(2, DB::table('messages')->count());
        } finally {
            DB::setDefaultConnection($before);
        }
    }

    // ── Jumping to an old message (pinned banner, search) ───────────────

    private function ids($page): array
    {
        return array_map(fn ($m) => $m->id, $page->get('messages'));
    }

    public function test_after_jumping_to_an_old_message_the_newer_ones_come_back(): void
    {
        $old = $this->message($this->friend, 'very old');
        $all = collect(range(1, 100))->map(fn ($i) => $this->message($i % 2 ? $this->me : $this->friend, "m$i")->id);

        $page = $this->openChat($this->me)->assertSet('hasNewerMessages', false)
            ->call('loadMessageContext', $old->id)->assertSet('hasNewerMessages', true);
        $this->assertContains($old->id, $this->ids($page));
        $this->assertSame($all[19], max($this->ids($page))); // 20 messages after it

        // Scrolling down loads the next ones in order, without gaps or repeats
        $page->call('loadNewerMessages');
        $ids = $this->ids($page);
        $this->assertSame(range($old->id, $all[49]), $ids);

        $page->call('loadNewerMessages')->call('loadNewerMessages')->assertSet('hasNewerMessages', false);
        $this->assertSame($all->last(), max($this->ids($page)));
        $this->assertSame(count($this->ids($page)), count(array_unique($this->ids($page))));

        // "Go to latest" shows the newest 50 again
        $page->call('loadMessageContext', $old->id)->call('jumpToLatest')
            ->assertSet('hasNewerMessages', false)->assertDispatched('scroll-to-bottom');
        $this->assertSame($all->slice(-50)->values()->all(), $this->ids($page));
    }

    public function test_sending_while_an_old_part_is_shown_goes_back_to_the_latest(): void
    {
        $old = $this->message($this->friend, 'very old');
        $all = collect(range(1, 60))->map(fn ($i) => $this->message($this->friend, "m$i")->id);

        $page = $this->openChat($this->me)->call('loadMessageContext', $old->id)
            ->set('body', 'new one')->call('sendMessage')->assertSet('hasNewerMessages', false);

        $ids  = $this->ids($page);
        $mine = Message::where('body', 'new one')->value('id');
        $this->assertSame($mine, end($ids));
        $this->assertSame($all->last(), $ids[count($ids) - 2]); // nothing missing before it
    }

    public function test_an_incoming_message_does_not_leave_a_gap_while_an_old_part_is_shown(): void
    {
        $old = $this->message($this->friend, 'very old');
        collect(range(1, 60))->each(fn ($i) => $this->message($this->friend, "m$i"));

        $page = $this->openChat($this->me)->call('loadMessageContext', $old->id);
        $before = $this->ids($page);

        $incoming = $this->message($this->friend, 'just arrived');
        $page->call('appendMessage', ['id' => $incoming->id, 'conversation_id' => $this->chat->id]);

        $this->assertSame($before, $this->ids($page));
        $page->call('jumpToLatest');
        $this->assertContains($incoming->id, $this->ids($page));
    }
}
