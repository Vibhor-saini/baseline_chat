<?php

namespace Tests\Feature;

use App\Events\MessageSent;
use App\Events\PollUpdated;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ThreadReply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

/** "@everyone" in a group, polls that end, and secret polls. */
class EveryoneAndPollEndTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;
    private User $ravi;
    private Conversation $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setTime(11, 0));   // so "in 4 hours" is still today

        [$this->me, $this->asha, $this->ravi] = array_map(fn ($name) => User::create([
            'name' => $name, 'email' => uniqid() . '@example.com', 'password' => 'password',
            'is_admin' => false, 'account_status' => 'active',
        ])->fresh(), ['Me', 'Asha', 'Ravi']);

        // I am the admin; Asha and Ravi are members
        $this->group = Conversation::create([
            'is_group' => true, 'name' => 'Office Group', 'created_by' => $this->me->id,
            'status' => 'accepted', 'last_message_at' => now(),
        ])->fresh();
        $this->group->members()->attach([
            $this->me->id => ['role' => 'admin'], $this->asha->id => ['role' => 'member'], $this->ravi->id => ['role' => 'member'],
        ]);
    }

    private function open(User $user)
    {
        return Livewire::actingAs($user)->test(Chat::class)->call('selectConversation', $this->group->id);
    }

    private function say(User $user, string $body): Message
    {
        $this->open($user)->set('body', $body)->call('sendMessage');

        return $this->group->messages()->latest('id')->first();
    }

    private function poll(string $ends = '', string $at = ''): Message
    {
        $this->open($this->me)->call('openPollModal')
            ->set('pollQuestion', 'Lunch?')->set('pollOptions', ['Pizza', 'Dosa'])
            ->set('pollEnds', $ends)->set('pollEndsAt', $at)
            ->call('createPoll')->assertHasNoErrors()->assertSet('showPollModal', false)->assertSet('pollEnds', '');

        return $this->group->messages()->where('type', 'poll')->latest('id')->first();
    }

    private function option(Message $poll): int
    {
        return DB::table('poll_options')->where('message_id', $poll->id)->value('id');
    }

    /* ── @everyone ───────────────────────────────────────────────────── */

    public function test_an_admin_reaches_the_whole_group_even_when_muted(): void
    {
        DB::table('conversation_user')->insert([
            'conversation_id' => $this->group->id, 'user_id' => $this->ravi->id, 'muted_until' => now()->addYear(),
        ]);
        Event::fake([MessageSent::class]);
        $this->assertTrue($this->say($this->me, 'Meeting at 5 @Everyone!')->mention_everyone);

        $both = [$this->asha->id, $this->ravi->id];
        foreach ([false, true] as $muted) {
            Event::assertDispatched(MessageSent::class, function ($e) use ($both, $muted) {
                if ($e->message['recipient_muted'] !== $muted) return false;
                $this->assertEqualsCanonicalizing($both, $e->message['mentioned_ids']);
                return $e->message['mention_everyone'];
            });
        }
        $this->open($this->asha)->assertSeeHtml('<span class="msg-mention msg-mention--me msg-mention--everyone">@Everyone</span>');
    }

    public function test_from_a_member_it_is_only_text(): void
    {
        Event::fake([MessageSent::class]);
        $this->assertFalse($this->say($this->asha, '@everyone and @Ravi')->mention_everyone);

        Event::assertDispatched(MessageSent::class, fn ($e) => $e->message['mentioned_ids'] === [$this->ravi->id] && ! $e->message['mention_everyone']);
        $this->open($this->ravi)->assertDontSeeHtml('msg-mention--everyone')->assertSeeHtml('data-everyone="0"');
        $this->open($this->me)->assertSeeHtml('data-everyone="1"');

        // Becoming an admin later does not change what was sent before
        $this->group->members()->updateExistingPivot($this->asha->id, ['role' => 'admin']);
        $this->open($this->ravi)->assertDontSeeHtml('msg-mention--everyone');
    }

    public function test_where_everyone_does_not_count(): void
    {
        $this->assertFalse($this->say($this->me, 'mail me@everyone or @everyones')->mention_everyone);

        $sent = $this->say($this->me, '@everyone lunch');
        $forward = Message::create(['conversation_id' => $this->group->id, 'sender_id' => $this->me->id, 'type' => 'text',
            'body' => $sent->body, 'forwarded_from_id' => $sent->id]);
        $this->assertFalse($forward->mention_everyone);

        $chat = Conversation::create(['user_one_id' => $this->me->id, 'user_two_id' => $this->asha->id, 'status' => 'accepted']);
        $this->assertFalse(Message::create(['conversation_id' => $chat->id, 'sender_id' => $this->me->id, 'type' => 'text', 'body' => '@everyone'])->mention_everyone);

        $reply = new ThreadReply(['body' => '@everyone']);
        $this->assertSame([], $reply->mentionedIn([$this->asha->id => 'Asha']));
        $this->assertStringNotContainsString('msg-mention', $reply->bodyHtml([$this->asha->id => 'Asha']));
    }

    public function test_adding_it_in_an_edit_does_not_pretend_to_have_told_everyone(): void
    {
        $message = $this->say($this->me, 'lunch');
        $this->open($this->me)->call('startEdit', $message->id)->set('editBody', '@everyone lunch')->call('updateMessage')
            ->assertDontSeeHtml('msg-mention--everyone');
        $this->assertSame('@everyone lunch', $message->fresh()->body);
        $this->assertFalse($message->fresh()->mention_everyone);
    }

    /* ── Secret poll ─────────────────────────────────────────────────── */

    public function test_a_secret_poll_never_shows_names(): void
    {
        $this->open($this->me)->call('openPollModal')->assertSee('Secret poll')
            ->set('pollQuestion', 'Lunch?')->set('pollOptions', ['Pizza', 'Dosa'])->set('pollSecret', true)->call('createPoll')
            ->assertSet('pollSecret', false);
        $poll = $this->group->messages()->sole();
        $this->open($this->asha)->call('votePoll', $poll->id, $this->option($poll));

        foreach ([$this->me, $this->asha, $this->ravi] as $viewer) {
            $page = $this->open($viewer)->assertSee('Secret poll: names are not shown')->assertSee('1 person voted')->assertDontSee('View votes')
                ->call('showPollVotes', $poll->id)->assertSet('pollVotesFor', null)->assertDontSeeHtml('id="pollVotes"');
            $answer = $page->instance()->polls[$poll->id]['options'][0];
            $this->assertSame([1, [], $viewer->is($this->asha)], [$answer['count'], $answer['people'], $answer['mine']]);
        }

        $this->assertFalse($this->poll()->poll_secret);
        $this->open($this->me)->call('votePoll', $this->group->messages()->latest('id')->first()->id, DB::table('poll_options')->orderByDesc('id')->value('id'))
            ->assertSee('View votes');
    }

    /* ── Poll end time ───────────────────────────────────────────────── */

    public function test_a_poll_ends_at_its_time(): void
    {
        $poll = $this->poll('4h');
        $page = $this->open($this->asha)->assertSee('Ends: Today, 3:00 PM')->assertSeeHtml('data-poll-ends')
            ->call('votePoll', $poll->id, $this->option($poll))->assertSee('1 person voted');

        $this->travel(4)->hours();
        $this->travel(1)->seconds();
        Event::fake([PollUpdated::class]);
        // The page was open the whole time and still shows the answers as buttons
        $page->call('votePoll', $poll->id, $this->option($poll))
            ->assertDispatched('drop-send-error', message: 'This poll has ended.')
            ->assertSee('Poll ended')->assertSee('1 person voted')->assertDontSeeHtml('data-poll-ends');
        $this->assertSame(1, DB::table('poll_votes')->count());
        Event::assertNotDispatched(PollUpdated::class);
    }

    public function test_choosing_the_end(): void
    {
        $this->assertNull($this->poll()->poll_ends_at);
        $this->assertTrue($this->poll('7d')->poll_ends_at->equalTo(now()->addDays(7)->startOfSecond()));
        $at = now()->addDay()->setTime(18, 30);
        $this->assertSame($at->format('Y-m-d H:i'), $this->poll('custom', $at->format('Y-m-d\TH:i'))->poll_ends_at->format('Y-m-d H:i'));
        $this->open($this->asha)->assertSee('Ends: Tomorrow, 6:30 PM');

        $page = $this->open($this->me)->call('openPollModal')->set('pollQuestion', 'Lunch?')->set('pollOptions', ['a', 'b']);
        foreach ([['custom', ''], ['custom', '2026-02-31T10:00'], ['custom', now()->subHour()->format('Y-m-d\TH:i')],
            ['custom', now()->addYears(2)->format('Y-m-d\TH:i')], ['99h', '']] as [$ends, $at]) {
            $page->set('pollEnds', $ends)->set('pollEndsAt', $at)->call('createPoll')->assertHasErrors('pollEndsAt');
        }
        $this->assertSame(3, $this->group->messages()->count());
    }

    public function test_only_the_person_who_made_it_ends_it_early(): void
    {
        $poll = $this->poll('1d');
        Event::fake([PollUpdated::class]);
        $asha = $this->open($this->asha)->assertDontSee('End poll')->call('endPoll', $poll->id);
        $this->assertTrue($poll->fresh()->poll_ends_at->isFuture());
        Event::assertNotDispatched(PollUpdated::class);

        $this->open($this->me)->assertSee('End poll')->call('endPoll', $poll->id)->assertSee('Poll ended')->assertDontSee('End poll');
        Event::assertDispatchedTimes(PollUpdated::class, 1);

        $this->travel(1)->seconds();
        $this->actingAs($this->asha);
        $asha->call('refreshPolls')->assertSee('Poll ended');

        // Ending it again does not move the time
        $before = $poll->fresh()->poll_ends_at;
        $this->travel(5)->minutes();
        $this->open($this->me)->call('endPoll', $poll->id);
        $this->assertTrue($before->equalTo($poll->fresh()->poll_ends_at));
    }
}
