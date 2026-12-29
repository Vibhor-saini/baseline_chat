<?php

namespace Tests\Feature;

use App\Events\TaskChanged;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class TaskTest extends TestCase
{
    use RefreshDatabase;

    private User $asha;
    private User $ravi;
    private User $meena;
    private Conversation $chat;
    private Conversation $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-12-24 12:00');
        Event::fake([TaskChanged::class]);

        [$this->asha, $this->ravi, $this->meena] = array_map(
            fn ($name) => User::factory()->create(['name' => $name, 'account_status' => 'active']), ['Asha', 'Ravi', 'Meena']);
        $this->chat  = Conversation::create(['user_one_id' => $this->asha->id, 'user_two_id' => $this->ravi->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $this->group = Conversation::create(['is_group' => true, 'name' => 'Office', 'created_by' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $this->group->members()->attach([$this->asha->id => ['role' => 'admin'], $this->ravi->id => ['role' => 'member'], $this->meena->id => ['role' => 'member']]);
    }

    private function message(User $from, string $body, ?Conversation $in = null, string $type = 'text'): Message
    {
        return Message::create(['conversation_id' => ($in ?? $this->group)->id, 'sender_id' => $from->id, 'body' => $body, 'type' => $type]);
    }

    private function page(User $user, ?Conversation $chat = null)
    {
        $page = Livewire::actingAs($user)->test(Chat::class);

        return $chat ? $page->call('selectConversation', $chat->id) : $page;
    }

    private function task(User $by, User $for, array $with = []): Task
    {
        return Task::create($with + ['title' => 'Call the client', 'created_by' => $by->id, 'assigned_to' => $for->id]);
    }

    public function test_a_message_becomes_a_task_for_somebody_in_the_group(): void
    {
        $message = $this->message($this->meena, "Send the\n report");

        $this->page($this->asha, $this->group)->call('openTaskModal', $message->id)
            ->assertSet('showTaskModal', true)->assertSet('taskTitle', 'Send the report')->assertSet('taskFor', $this->asha->id)
            ->set('taskFor', $this->ravi->id)->set('taskDue', '2026-12-28')
            ->call('saveTask')->assertHasNoErrors()->assertSet('showTaskModal', false)
            ->assertSee('Ravi, due 28 Dec');

        $task = Task::sole();
        $this->assertSame([$message->id, $this->group->id, $this->asha->id, $this->ravi->id],
            [$task->message_id, $task->conversation_id, $task->created_by, $task->assigned_to]);
        Event::assertDispatched(TaskChanged::class, function ($event) {
            $names = array_map(fn ($c) => $c->name, $event->broadcastOn());
            return $event->broadcastWith()['notifyId'] === $this->ravi->id && ! in_array('private-chat.' . $this->group->id, $names);
        });

        $ravi = $this->page($this->ravi)->assertSet('newTasks', 1);
        $ravi->call('openTasks')->assertSet('newTasks', 0)->assertSee('Send the report')->assertSee('Given by Asha')->assertSee('In group Office');
        $this->assertNotNull($task->fresh()->seen_at);
        // Under the message only for the two of them, not for the rest of the group
        $this->page($this->asha, $this->group)->assertSee('Ravi, due 28 Dec')->assertDontSeeHtml('Mark as done: Send');
        $this->page($this->meena, $this->group)->assertDontSee('Ravi, due 28 Dec')->assertDontSeeHtml('class="task-line"');
    }

    public function test_a_task_for_myself_is_private(): void
    {
        $message = $this->message($this->ravi, 'Bring the keys');
        $this->page($this->asha, $this->group)->call('openTaskModal', $message->id)->set('taskTitle', 'Ask about keys')->call('saveTask')
            ->assertSeeHtml('class="task-line"');

        $this->page($this->ravi, $this->group)->assertDontSeeHtml('class="task-line"')->assertDontSee('Ask about keys');
        Event::assertDispatched(TaskChanged::class, fn ($event) => count($event->broadcastOn()) === 1
            && $event->broadcastOn()[0]->name === 'private-user.' . $this->asha->id && ! isset($event->broadcastWith()['title']));
    }

    public function test_in_a_chat_of_two_my_message_is_for_the_other_person(): void
    {
        $page = $this->page($this->asha, $this->chat);
        $page->call('openTaskModal', $this->message($this->asha, 'Please book a table', $this->chat)->id)->assertSet('taskFor', $this->ravi->id);
        $page->call('openTaskModal', $this->message($this->ravi, 'Please call me', $this->chat)->id)->assertSet('taskFor', $this->asha->id);
        $page->call('openTaskModal', $this->message($this->ravi, '', $this->chat, 'voice')->id)->assertSet('taskTitle', 'Voice message from Ravi');
    }

    public function test_messages_of_other_chats_can_not_be_used(): void
    {
        $private = $this->message($this->asha, 'between us', $this->chat);
        $this->page($this->meena)->call('openTaskModal', $private->id)->assertSet('showTaskModal', false)
            ->set('taskMessageId', $private->id)->set('taskTitle', 'x')->set('taskFor', $this->meena->id)->call('saveTask');
        $this->assertSame(0, Task::count());

        $deleted = $this->message($this->ravi, 'gone');
        $deleted->delete();
        $this->page($this->asha)->call('openTaskModal', $deleted->id)->assertSet('showTaskModal', false);
    }

    public function test_only_people_of_the_chat_can_get_it(): void
    {
        $outsider = User::factory()->create(['account_status' => 'active']);
        $page = $this->page($this->asha, $this->group)->call('openTaskModal', $this->message($this->asha, 'Do it')->id);
        $page->set('taskFor', $outsider->id)->call('saveTask')->assertHasErrors('taskFor');

        $this->ravi->forceFill(['account_status' => 'suspended'])->save();
        $page->set('taskFor', $this->ravi->id)->call('saveTask')->assertHasErrors('taskFor');
        $this->assertSame(0, Task::count());
    }

    public function test_a_block_or_an_admins_only_group_leaves_only_myself(): void
    {
        DB::table('user_blocks')->insert(['blocker_id' => $this->ravi->id, 'blocked_id' => $this->asha->id]);
        $page = $this->page($this->asha, $this->chat)->call('openTaskModal', $this->message($this->asha, 'Do it', $this->chat)->id);
        $this->assertSame([$this->asha->id], array_column($page->instance()->taskPeople, 'id'));

        $this->group->forceFill(['admins_only' => true])->save();
        $id = $this->message($this->asha, 'News')->id;
        $this->assertCount(1, $this->page($this->ravi, $this->group)->call('openTaskModal', $id)->instance()->taskPeople);
        $this->assertCount(4, $this->page($this->asha, $this->group)->call('openTaskModal', $id)->instance()->taskPeople);   // with "Anyone in the group"
    }

    public function test_the_title_and_date_are_checked(): void
    {
        $page = $this->page($this->asha)->call('openTaskModal');
        $page->set('taskTitle', '   ')->call('saveTask')->assertHasErrors('taskTitle');
        $page->set('taskTitle', str_repeat('é', 201))->call('saveTask')->assertHasErrors('taskTitle');
        $page->set('taskTitle', 'Buy tea');
        foreach (['2026-12-23', '2026-02-31', 'soon'] as $bad) $page->set('taskDue', $bad)->call('saveTask')->assertHasErrors('taskDue');
        $page->set('taskDue', '2026-12-24')->call('saveTask')->assertHasNoErrors();
        $this->assertSame('today', Task::sole()->dueLabel());
    }

    public function test_done_by_the_person_it_is_for_and_nobody_else(): void
    {
        $task = $this->task($this->asha, $this->ravi, ['message_id' => $this->message($this->asha, 'x')->id, 'conversation_id' => $this->group->id]);

        $this->page($this->meena)->call('setTaskDone', $task->id, true);
        $this->page($this->asha)->call('openTasks')->call('showTaskTab', 'given')->assertDontSeeHtml("setTaskDone({$task->id}")->call('setTaskDone', $task->id, true);
        $this->assertNull($task->fresh()->done_at);

        $this->page($this->ravi, $this->group)->call('setTaskDone', $task->id, true)->assertSee('Done by you');
        $this->assertSame($this->ravi->id, (int) $task->fresh()->done_by);
        Event::assertDispatched(TaskChanged::class, fn ($e) => $e->broadcastWith()['action'] === 'done' && $e->broadcastWith()['notifyId'] === $this->asha->id);

        $this->page($this->asha)->call('openTasks')->assertDontSee('Call the client')->call('showTaskTab', 'done')->assertSee('Done by Ravi')
            ->call('setTaskDone', $task->id, false);
        $this->assertNotNull($task->fresh()->done_at);
        $this->page($this->ravi)->call('setTaskDone', $task->id, false);
        $this->page($this->asha)->call('openTasks')->call('showTaskTab', 'given')->assertSee('Call the client');
    }

    public function test_only_the_maker_can_change_or_remove_it(): void
    {
        $task = $this->task($this->asha, $this->ravi, ['message_id' => $this->message($this->asha, 'x')->id, 'conversation_id' => $this->group->id, 'seen_at' => now(), 'due_on' => '2026-12-20']);

        $this->page($this->ravi)->call('editTask', $task->id)->assertSet('showTaskModal', false)->call('deleteTask', $task->id)
            ->set('taskId', $task->id)->set('taskTitle', 'Mine now')->set('taskFor', $this->ravi->id)->call('saveTask');
        $this->assertSame('Call the client', $task->fresh()->title);

        // The old date may stay, and the new person sees it as new
        $this->page($this->asha)->call('editTask', $task->id)->assertSet('taskDue', '2026-12-20')
            ->set('taskFor', $this->meena->id)->call('saveTask')->assertHasNoErrors();
        $this->assertSame($this->meena->id, $task->fresh()->assigned_to);
        $this->assertNull($task->fresh()->seen_at);
        Event::assertDispatched(TaskChanged::class, fn ($e) => $e->broadcastWith()['notifyId'] === $this->meena->id
            && in_array('private-user.' . $this->ravi->id, array_map(fn ($c) => $c->name, $e->broadcastOn())));

        $this->page($this->asha)->call('deleteTask', $task->id);
        $this->assertSame(0, Task::count());
    }

    public function test_late_tasks_come_first_and_those_without_a_date_last(): void
    {
        foreach (['no date' => null, 'later' => '2026-12-30', 'late' => '2026-12-23'] as $title => $due) $this->task($this->asha, $this->asha, ['title' => $title, 'due_on' => $due]);

        $page = $this->page($this->asha)->call('openTasks')->assertSee('Late, was due yesterday');
        $this->assertSame(['late', 'later', 'no date'], array_column($page->instance()->tasks, 'title'));
    }

    public function test_after_leaving_the_group_the_task_stays_without_a_way_in(): void
    {
        $this->task($this->asha, $this->ravi, ['message_id' => $this->message($this->asha, 'x')->id, 'conversation_id' => $this->group->id]);
        $this->page($this->ravi)->call('openTasks')->assertSeeHtml('Open the message');

        $this->group->removeMember($this->ravi->id);
        $this->page($this->ravi)->call('openTasks')->assertSee('Call the client')->assertDontSee('In group Office')->assertDontSeeHtml('Open the message');
    }

    public function test_a_deleted_account_does_not_break_the_list(): void
    {
        $this->task($this->asha, $this->ravi, ['done_at' => now(), 'done_by' => $this->asha->id]);
        $this->task($this->asha, $this->ravi, ['title' => 'Still open']);
        DB::table('conversations')->delete();
        $this->asha->delete();

        $this->page($this->ravi)->call('openTasks')->assertSee('Still open')->assertSee('Given by a deleted user')
            ->call('showTaskTab', 'done')->assertSee('Call the client');
    }

    public function test_the_notification_link_opens_the_tasks_screen(): void
    {
        $this->actingAs($this->asha)->get('/chat?tasks=1')->assertOk()->assertSee('tasks-page');
    }
}
