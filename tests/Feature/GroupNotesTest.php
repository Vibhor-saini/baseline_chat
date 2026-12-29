<?php

namespace Tests\Feature;

use App\Events\ConversationUpdated;
use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\GroupNote;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

class GroupNotesTest extends TestCase
{
    use RefreshDatabase;

    private User $asha;
    private User $ravi;
    private User $out;
    private Conversation $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2027-01-07 12:00');
        Event::fake([ConversationUpdated::class]);

        [$this->asha, $this->ravi, $this->out] = array_map(
            fn ($name) => User::factory()->create(['name' => $name, 'account_status' => 'active']), ['Asha', 'Ravi', 'Outsider']);
        $this->group = $this->group('Office');
    }

    private function group(string $name): Conversation
    {
        $group = Conversation::create(['is_group' => true, 'name' => $name, 'created_by' => $this->asha->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $group->members()->attach([$this->asha->id => ['role' => 'admin'], $this->ravi->id => ['role' => 'member']]);

        return $group;
    }

    private function notes(User $user)
    {
        return Livewire::actingAs($user)->test(Chat::class)->call('selectConversation', $this->group->id)->call('setActiveTab', 'notes');
    }

    private function save(User $by, string $body): GroupNote
    {
        return GroupNote::create(['conversation_id' => $this->group->id, 'saved_by' => $by->id, 'body' => $body]);
    }

    private function lines(): array
    {
        return Message::where('type', 'system')->orderBy('id')->pluck('body')->all();
    }

    public function test_any_member_writes_and_the_others_read(): void
    {
        $this->notes($this->ravi)->assertSee('No notes yet')->call('editNote')
            ->set('noteBody', "# Rules\r\n- Be on time  \n\nSee https://example.com/a <b>x</b>\n\n")->call('saveNote')
            ->assertSet('noteEditing', false)->assertSee('Last changed by you')
            ->assertSeeHtml('<h3>Rules</h3>')->assertSeeHtml('<p class="note-point">Be on time</p>')
            ->assertSeeHtml('href="https://example.com/a"')->assertDontSeeHtml('<b>x</b>');

        $this->assertSame("# Rules\n- Be on time\n\nSee https://example.com/a <b>x</b>", GroupNote::sole()->body);
        $this->assertSame(['Ravi changed the notes'], $this->lines());
        Event::assertDispatched(ConversationUpdated::class, fn ($e) => $e->userId === $this->asha->id);
        $this->notes($this->asha)->assertSee('Last changed by Ravi')->assertSee('Be on time');
    }

    public function test_the_chat_gets_one_line_for_several_saves_in_a_row(): void
    {
        $page  = $this->notes($this->asha);
        $write = fn (string $text) => $page->call('editNote')->set('noteBody', $text)->call('saveNote');

        $write('one'); $write('two'); $write('two');
        $this->assertSame(2, GroupNote::count());          // the same text again is no new save
        $this->assertCount(1, $this->lines());

        $this->travel(11)->minutes();
        $write('three'); $write('');
        $this->assertSame(['Asha changed the notes', 'Asha changed the notes', 'Asha cleared the notes'], $this->lines());
        $page->assertSee('No notes yet')->assertSee('History');
    }

    public function test_two_people_writing_do_not_overwrite_each_other(): void
    {
        $this->save($this->asha, "Phone 1\nWifi abc");
        $page = $this->notes($this->ravi)->call('editNote')->assertSet('noteBody', "Phone 1\nWifi abc")->set('noteBody', "Phone 2\nWifi abc");
        $asha = $this->save($this->asha, "Phone 1\nWifi xyz");

        $page->call('saveNote')->assertSet('noteEditing', true)->assertSet('noteBody', "Phone 2\nWifi abc")
            ->assertSee('Asha saved new notes while you were writing')->assertSee('Wifi xyz');
        $this->assertSame([['-', 'Wifi abc'], ['+', 'Wifi xyz']], $page->instance()->noteConflict());
        $this->assertSame($asha->id, GroupNote::max('id'));

        // Yet another save in between: "save mine" was about the one shown
        $newest = $this->save($this->asha, 'Newest');
        $page->call('saveNote', $asha->id)->assertSet('noteEditing', true);
        $this->assertSame($newest->id, GroupNote::max('id'));

        $page->call('saveNote', $newest->id)->assertSet('noteEditing', false);
        $this->assertSame("Phone 2\nWifi abc", GroupNote::latestIn($this->group->id)->body);
        $this->assertSame(4, GroupNote::count());
    }

    public function test_the_history_shows_what_changed_and_brings_old_notes_back(): void
    {
        $first = $this->save($this->asha, "a\nb\nc");
        $last  = $this->save($this->ravi, "a\nx\nc\nd");

        $page = $this->notes($this->asha)->call('openNoteHistory')->assertSee('Ravi')->assertSee('shown now')->call('showNoteSave', $last->id);
        $this->assertSame([['-', 'b'], ['+', 'x'], ['+', 'd']], $page->instance()->noteShownChanges());

        $page->call('showNoteSave', $first->id)->assertSee('Bring back these notes')->call('restoreNote', $first->id)->assertSet('noteHistory', false);
        $this->assertSame("a\nb\nc", GroupNote::latestIn($this->group->id)->body);
        $this->assertSame(['Asha brought back older notes'], $this->lines());
        $this->assertSame(3, GroupNote::count());
    }

    public function test_only_the_last_saves_are_kept(): void
    {
        foreach (range(1, 55) as $n) $this->save($this->ravi, "v$n");
        $page = $this->notes($this->asha)->call('editNote')->set('noteBody', 'new')->call('saveNote')->call('openNoteHistory');

        $this->assertSame(GroupNote::HISTORY + 1, GroupNote::count());
        $this->assertCount(GroupNote::HISTORY, $page->instance()->noteSaves());
    }

    public function test_unsaved_writing_stays_with_its_group(): void
    {
        $other = $this->group('Second');
        $page  = $this->notes($this->ravi)->call('editNote')->set('noteBody', 'half a sent')
            ->call('selectConversation', $other->id)->assertSet('noteEditing', false)->assertDontSee('half a sent')
            ->call('editNote')->set('noteBody', 'second')->call('saveNote');
        $this->assertSame($other->id, GroupNote::sole()->conversation_id);

        $page->call('selectConversation', $this->group->id)->assertSet('noteEditing', true)->assertSet('noteBody', 'half a sent')->call('saveNote');
        $this->assertSame('half a sent', GroupNote::latestIn($this->group->id)->body);
    }

    public function test_who_may_not_write_or_read(): void
    {
        $save = $this->save($this->asha, 'Secret');
        $this->save($this->asha, 'Secret 2');

        // Only admins may write: also when that was switched on while somebody was writing
        $page = $this->notes($this->ravi)->call('editNote')->set('noteBody', 'mine');
        $this->group->forceFill(['admins_only' => true])->save();
        $page->call('saveNote')->call('stopNote')->call('restoreNote', $save->id);
        $this->notes($this->ravi)->assertSee('Secret 2')->assertDontSeeHtml('wire:click="editNote"')->call('editNote')->assertSet('noteEditing', false);
        $this->assertSame(2, GroupNote::count());

        // Removed from the group with the notes open
        $page = $this->notes($this->ravi)->assertSee('Secret 2');
        $this->group->removeMember($this->ravi->id);
        $page->call('openNoteHistory')->assertDontSee('Secret 2')->assertSet('selectedConversationId', null);
        $this->assertNull($page->instance()->note());

        // A save of another group
        $mine = Conversation::create(['is_group' => true, 'name' => 'Mine', 'status' => 'accepted', 'last_message_at' => now()]);
        $mine->members()->attach([$this->out->id => ['role' => 'admin']]);
        $page = Livewire::actingAs($this->out)->test(Chat::class)->call('selectConversation', $mine->id)->call('setActiveTab', 'notes')
            ->call('openNoteHistory')->call('showNoteSave', $save->id)->assertDontSee('Secret')->call('restoreNote', $save->id);
        $this->assertSame([], $page->instance()->noteShownChanges());
        $this->assertSame(2, GroupNote::count());
    }

    public function test_teams_have_no_notes(): void
    {
        $this->save($this->asha, 'Old team notes');
        $this->group->forceFill(['is_team' => true])->save();

        $this->notes($this->ravi)->assertDontSee('Old team notes')->assertDontSeeHtml("setActiveTab('notes')")
            ->call('editNote')->assertSet('noteEditing', false)
            ->call('selectConversation', $this->group->id)->assertSet('activeTab', 'chat');
        $this->assertSame(1, GroupNote::count());   // what was written is kept
    }

    public function test_too_long_and_in_a_chat_of_two(): void
    {
        $this->notes($this->asha)->call('editNote')->set('noteBody', str_repeat('a', GroupNote::MAX_LENGTH + 1))->call('saveNote')
            ->assertHasErrors('noteBody')->assertSet('noteEditing', true);

        $chat = Conversation::create(['user_one_id' => $this->asha->id, 'user_two_id' => $this->ravi->id, 'status' => 'accepted', 'last_message_at' => now()]);
        Livewire::actingAs($this->ravi)->test(Chat::class)->call('selectConversation', $this->group->id)->call('setActiveTab', 'notes')
            ->call('selectConversation', $chat->id)->assertSet('activeTab', 'chat')->assertDontSeeHtml("setActiveTab('notes')")
            ->call('editNote')->assertSet('noteEditing', false);
        $this->assertSame(0, GroupNote::count());
    }
}
