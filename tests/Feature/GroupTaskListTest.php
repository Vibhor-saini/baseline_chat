<?php

namespace Tests\Feature;

use App\Events\TaskChanged;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class GroupTaskListTest extends TestCase
{
    use RefreshDatabase;

    private User $asha;
    private User $ravi;
    private User $meena;
    private User $out;
    private Conversation $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2027-01-05 12:00');
        Event::fake([TaskChanged::class]);

        [$this->asha, $this->ravi, $this->meena, $this->out] = array_map(
            fn ($name) => User::factory()->create(['name' => $name, 'account_status' => 'active']), ['Asha', 'Ravi', 'Meena', 'Outsider']);
        $this->group = Conversation::create(['is_group' => true, 'name' => 'Office', 'created_by' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $this->group->members()->attach([$this->asha->id => ['role' => 'admin'], $this->ravi->id => ['role' => 'member'], $this->meena->id => ['role' => 'member']]);
    }

    private function list(User $user)
    {
        return Livewire::actingAs($user)->test(Chat::class)->call('selectConversation', $this->group->id)->call('setActiveTab', 'tasks');
    }

    private function task(User $by, ?User $for = null, array $with = []): Task
    {
        return Task::create($with + ['title' => 'Book the hall', 'created_by' => $by->id, 'assigned_to' => $for?->id, 'conversation_id' => $this->group->id, 'for_group' => true]);
    }

    private function lines(): array
    {
        return Message::where('type', 'system')->orderBy('id')->pluck('body')->all();
    }

    public function test_any_member_adds_changes_and_finishes_and_the_chat_says_who(): void
    {
        $this->list($this->ravi)->assertSee('Nothing to do')->call('openGroupTaskModal')
            ->assertSet('taskFor', 0)->assertSee('Anyone in the group')
            ->set('taskTitle', 'Book the hall')->call('saveTask')->assertSet('showTaskModal', false)
            ->assertSee('Book the hall')->assertSee('For anyone')->assertSee('Added by you');
        $task = Task::sole();
        $this->assertTrue($task->for_group);
        $this->assertNull($task->assigned_to);

        $this->list($this->meena)->assertSee('Book the hall')->assertSee('Added by Ravi')
            ->call('editTask', $task->id)->assertSet('showTaskModal', false);
        $this->list($this->ravi)
            ->call('editTask', $task->id)->set('taskFor', $this->meena->id)->call('saveTask')->assertSee('For Meena')
            ->call('editTask', $task->id)->set('taskDue', '2027-01-06')->call('saveTask')->assertSee('Due tomorrow')
            ->call('editTask', $task->id)->call('saveTask');   // nothing changed: no line
        $this->list($this->meena)->call('setTaskDone', $task->id, true)->assertSee('Done by you')
            ->call('setTaskDone', $task->id, true)
            ->call('showGroupTaskTab', 'done')->assertSee('Done by you')
            ->call('setTaskDone', $task->id, false);
        $this->list($this->ravi)->call('deleteTask', $task->id);

        $this->assertSame([
            'Ravi added a task: "Book the hall"',
            'Ravi gave the task "Book the hall" to Meena',
            'Ravi changed the task "Book the hall"',
            'Meena finished the task "Book the hall"',
            'Meena reopened the task "Book the hall"',
            'Ravi removed the task "Book the hall"',
        ], $this->lines());
        $this->assertSame(0, Task::count());
    }

    public function test_the_person_it_is_for_is_notified_and_has_it_in_their_tasks(): void
    {
        $this->list($this->asha)->call('openGroupTaskModal')->set('taskTitle', 'Call the hotel')->set('taskFor', $this->ravi->id)->call('saveTask');

        $event = Event::dispatched(TaskChanged::class)[0][0];
        $this->assertSame($this->ravi->id, $event->broadcastWith()['notifyId']);
        // Not to the whole chat: the others don't have it
        $this->assertEqualsCanonicalizing(["private-user.{$this->asha->id}", "private-user.{$this->ravi->id}"], array_map(fn ($c) => $c->name, $event->broadcastOn()));
        Livewire::actingAs($this->ravi)->test(Chat::class)->assertSet('newTasks', 1)->call('openTasks')->assertSee('Call the hotel')->assertSee('In group Office');
        $this->assertSame(['Asha added a task for Ravi: "Call the hotel"'], $this->lines());
    }

    public function test_from_a_message_it_can_go_on_the_list_and_private_ones_stay_out(): void
    {
        $message = Message::create(['conversation_id' => $this->group->id, 'sender_id' => $this->asha->id, 'body' => 'We need chairs', 'type' => 'text']);
        $page = $this->list($this->ravi)->call('openTaskModal', $message->id)->set('taskFor', 0)->call('saveTask');
        $this->assertTrue(Task::sole()->for_group);
        $page->call('openTaskModal', $message->id)->set('taskTitle', 'My secret')->set('taskFor', $this->ravi->id)->call('saveTask')
            ->call('openTaskModal', $message->id)->set('taskTitle', 'Ask the shop')->set('taskFor', $this->meena->id)->call('saveTask');

        $this->list($this->meena)->assertSee('Ask the shop')->assertDontSee('My secret');
        $this->list($this->asha)->assertSee('We need chairs')->assertDontSee('Ask the shop')->assertDontSee('My secret')
            ->call('setActiveTab', 'chat')->assertSee('Anyone')->assertDontSee('Ask the shop')->assertDontSee('My secret')
            // A task between two people keeps its own rules
            ->call('setTaskDone', Task::where('title', 'Ask the shop')->value('id'), true);
        $this->assertNull(Task::where('title', 'Ask the shop')->value('done_at'));
    }

    public function test_outsiders_and_people_who_left_can_do_nothing(): void
    {
        $task = $this->task($this->ravi, $this->ravi);
        Livewire::actingAs($this->out)->test(Chat::class)->call('setTaskDone', $task->id, true)->call('deleteTask', $task->id)
            ->call('editTask', $task->id)->assertSet('showTaskModal', false)
            ->set('taskGroupId', $this->group->id)->set('taskTitle', 'Hello')->call('saveTask');

        $open = $this->list($this->ravi);
        $this->group->removeMember($this->ravi->id);
        $open->call('setTaskDone', $task->id, true)->call('openGroupTaskModal')->assertSet('showTaskModal', false);
        $this->assertSame(1, Task::count());
        $this->assertNull($task->fresh()->done_at);
        $this->assertNull($task->fresh()->assigned_to);   // anyone's again
        Livewire::actingAs($this->ravi)->test(Chat::class)->call('openTasks')->assertDontSee('Book the hall');
    }

    public function test_when_only_admins_may_write_others_tick_only_their_own(): void
    {
        $this->group->forceFill(['admins_only' => true])->save();
        $mine  = $this->task($this->asha, $this->ravi, ['title' => 'For Ravi']);
        $other = $this->task($this->ravi);

        $this->list($this->ravi)->assertDontSee('Add task')->call('openGroupTaskModal')->assertSet('showTaskModal', false)
            ->call('editTask', $mine->id)->assertSet('showTaskModal', false)
            ->call('setTaskDone', $other->id, true)->call('setTaskDone', $mine->id, true);
        $this->assertNotNull($mine->fresh()->done_at);
        $this->assertNull($other->fresh()->done_at);

        $asha = $this->task($this->asha, null, ['title' => 'For any admin']);
        $this->list($this->ravi)->call('setTaskDone', $asha->id, true);
        $this->assertNull($asha->fresh()->done_at);
        $this->list($this->asha)->assertSee('Add task')->call('setTaskDone', $other->id, true);
        $this->assertSame($this->asha->id, $other->fresh()->assigned_to);
        $this->list($this->ravi)->call('deleteTask', $other->id);
        $this->assertNull($other->fresh());
    }

    public function test_only_the_person_it_is_for_finishes_it_and_only_the_maker_removes_it(): void
    {
        $task = $this->task($this->ravi, $this->meena);

        // The maker only sees it, and a group admin who has nothing to do with it not even that
        $this->list($this->ravi)->assertSee('Book the hall')->assertSee('Only Meena can move this')->assertDontSeeHtml("moveTask({$task->id}");
        $this->list($this->asha)->assertDontSee('Book the hall');
        foreach ([$this->ravi, $this->asha] as $other) {
            $this->list($other)->call('setTaskDone', $task->id, true)->call('moveTask', $task->id, 'doing');
        }
        $this->assertSame('todo', $task->fresh()->column());

        $this->list($this->meena)->assertSeeHtml("moveTask({$task->id}")->assertDontSeeHtml("deleteTask({$task->id})")->assertDontSeeHtml("editTask({$task->id})")
            ->call('deleteTask', $task->id)->call('setTaskDone', $task->id, true);
        $this->assertNotNull($task->fresh()->done_at);
        $this->list($this->asha)->call('setTaskDone', $task->id, false)->call('deleteTask', $task->id);
        $this->assertNotNull($task->fresh()->done_at);
        $this->list($this->ravi)->assertSee('Done by Meena')->assertSeeHtml("deleteTask({$task->id})")->call('deleteTask', $task->id);
        $this->assertNull($task->fresh());
    }

    public function test_the_board_shows_only_what_concerns_me(): void
    {
        $this->task($this->ravi, $this->meena, ['title' => 'Not mine']);
        $this->task($this->asha, $this->ravi, ['title' => 'I gave it']);
        $this->task($this->ravi, $this->asha, ['title' => 'For me']);
        $this->task($this->ravi, null, ['title' => 'Who wants']);

        $page = $this->list($this->asha)->assertSee(['I gave it', 'For me', 'Who wants'])->assertDontSee('Not mine')->assertDontSee('Everyone (');
        $this->assertSame(3, $page->instance()->groupTaskCounts()['open']);

        // Once somebody takes the one for anyone, it leaves the lists of the others, and they are told
        $this->list($this->meena)->assertSee('Who wants')->call('moveTask', Task::where('title', 'Who wants')->value('id'), 'doing');
        $this->assertContains('private-' . Conversation::channelFor($this->group->id), array_map(fn ($c) => $c->name, Event::dispatched(TaskChanged::class)->last()[0]->broadcastOn()));
        // (the line in the chat still names it)
        $this->assertSame([], $this->list($this->asha)->instance()->groupTasks()['columns']['doing']);
        $this->assertCount(1, $this->list($this->ravi)->instance()->groupTasks()['columns']['doing']);

        // The maker left the group: its admin looks after the task, others still don't see it
        $kabir = User::factory()->create(['name' => 'Kabir', 'account_status' => 'active']);
        $this->group->members()->attach($kabir->id, ['role' => 'member']);
        $this->group->removeMember($this->ravi->id);
        $this->list($this->asha)->assertSee('Not mine');
        $this->list($kabir)->assertDontSee('Not mine');

        // Only the last finished ones, until all are asked for
        foreach (range(1, 12) as $i) $this->task($this->asha, $this->asha, ['title' => "Old $i.", 'done_at' => now()->subDays($i)]);
        $this->list($this->asha)->assertSee('Old 10.')->assertDontSee('Old 11.')->assertSee('Show all 12')
            ->set('boardAllDone', true)->assertSee('Old 12.')->assertDontSee('Show all');
    }

    public function test_a_card_moves_over_the_board_and_the_chat_says_so(): void
    {
        $task = $this->task($this->ravi, $this->meena);
        $page = $this->list($this->meena)->assertSeeInOrder(['To do', 'Book the hall', 'Nothing in progress.'])
            ->call('moveTask', $task->id, 'doing')->assertSeeInOrder(['Doing', 'Book the hall', 'Nothing done yet.'])
            ->call('moveTask', $task->id, 'doing')->call('moveTask', $task->id, 'nowhere');   // nothing to do: no line
        $this->assertSame('doing', $task->fresh()->column());
        $this->assertSame(['todo' => 0, 'doing' => 1, 'done' => 0, 'open' => 1], $page->instance()->groupTaskCounts());

        $page->call('moveTask', $task->id, 'todo')->call('moveTask', $task->id, 'done')->call('moveTask', $task->id, 'doing');
        $this->assertNull($task->fresh()->done_by);
        $page->call('moveTask', $task->id, 'done')->call('moveTask', $task->id, 'todo');
        $this->assertNull($task->fresh()->started_at);

        Livewire::actingAs($this->out)->test(Chat::class)->call('moveTask', $task->id, 'doing');
        $this->assertSame('todo', $task->fresh()->column());
        $this->assertSame([
            'Meena started the task "Book the hall"', 'Meena moved the task "Book the hall" back to To do',
            'Meena finished the task "Book the hall"', 'Meena started the task "Book the hall"',
            'Meena finished the task "Book the hall"', 'Meena reopened the task "Book the hall"',
        ], $this->lines());
    }

    public function test_who_starts_a_task_for_anyone_gets_it(): void
    {
        $task = $this->task($this->ravi);
        $this->list($this->meena)->call('moveTask', $task->id, 'doing')->assertSee('For you');
        $this->assertSame($this->meena->id, $task->fresh()->assigned_to);
        $this->list($this->asha)->call('moveTask', $task->id, 'done');
        $this->assertSame('doing', $task->fresh()->column());
        Livewire::actingAs($this->meena)->test(Chat::class)->assertSet('newTasks', 0)->call('openTasks')->assertSeeHtml('class="task-doing"');

        // She leaves: open for anyone again, and nobody is on it
        $this->group->removeMember($this->meena->id);
        $this->assertSame(['todo', null], [$task->fresh()->column(), $task->fresh()->assigned_to]);

        // Somebody else gets it: not started yet
        $task->update(['assigned_to' => $this->ravi->id, 'started_at' => now()]);
        $this->list($this->ravi)->call('editTask', $task->id)->set('taskFor', $this->asha->id)->call('saveTask');
        $this->assertSame('todo', $task->fresh()->column());
    }

    public function test_admins_look_after_a_task_whose_maker_is_gone(): void
    {
        $task = $this->task($this->ravi, $this->meena);
        $this->list($this->asha)->call('deleteTask', $task->id)->call('editTask', $task->id)->assertSet('showTaskModal', false);
        $this->assertNotNull($task->fresh());

        $this->group->removeMember($this->ravi->id);
        $this->list($this->meena)->call('deleteTask', $task->id);
        $this->assertNotNull($task->fresh());
        $this->list($this->asha)->call('editTask', $task->id)->assertSet('showTaskModal', true)->call('closeTaskModal')->call('deleteTask', $task->id);
        $this->assertNull($task->fresh());
    }

    public function test_a_deleted_account_leaves_the_list_as_it_was(): void
    {
        $this->task($this->ravi, $this->ravi);
        $this->ravi->delete();
        $this->list($this->asha)->assertSee('Book the hall')->assertSee('For anyone')->assertSee('Added by a deleted user');
    }

    public function test_a_chat_of_two_has_no_list(): void
    {
        $chat = Conversation::create(['user_one_id' => $this->asha->id, 'user_two_id' => $this->ravi->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $this->list($this->asha)->call('selectConversation', $chat->id)->assertSet('activeTab', 'chat')
            ->call('openGroupTaskModal')->assertSet('showTaskModal', false);
    }
}
