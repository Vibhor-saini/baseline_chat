<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class GroupsMenuTest extends TestCase
{
    use RefreshDatabase;

    private User $asha;
    private User $ravi;
    private Conversation $chat;
    private Conversation $group;
    private Conversation $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        [$this->asha, $this->ravi] = array_map(fn ($name) => User::factory()->create(['name' => $name, 'is_admin' => false, 'account_status' => 'active']), ['Asha', 'Ravi']);
        $this->chat  = Conversation::create(['user_one_id' => $this->asha->id, 'user_two_id' => $this->ravi->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $this->group = $this->group('Office Party');
        $this->team  = $this->group('Office Heroes');
        $this->team->forceFill(['is_team' => true])->save();
    }

    private function group(string $name): Conversation
    {
        $group = Conversation::create(['is_group' => true, 'name' => $name, 'status' => 'accepted', 'last_message_at' => now()]);
        $group->members()->attach([$this->asha->id => ['role' => 'admin'], $this->ravi->id => ['role' => 'member']]);

        return $group;
    }

    private function ids(array $list): array
    {
        return array_map(fn ($c) => $c->id, $list);
    }

    public function test_groups_are_in_their_own_list_and_not_among_the_chats(): void
    {
        $this->actingAs($this->asha)->get('/chat')->assertOk()->assertSee('Ravi')->assertDontSee('Office Party')->assertDontSee('New group')
            ->assertSee(route('chat.groups'))->assertSee('data-side="chats"', false);
        $this->actingAs($this->asha)->get('/groups')->assertOk()->assertSee('Office Party')->assertSee('New group')->assertDontSee('Office Heroes')
            ->assertSee('id="sideState" data-side="groups"', false);
        $this->actingAs($this->asha)->get('/teams')->assertOk()->assertSee('Office Heroes')->assertDontSee('Office Party')->assertDontSee('New group');

        $new = User::factory()->create(['is_admin' => false, 'account_status' => 'active']);
        $this->actingAs($new)->get('/groups')->assertOk()->assertSee('You are not in a group yet');
    }

    public function test_opening_a_group_from_the_chats_changes_the_list(): void
    {
        $page = Livewire::actingAs($this->asha)->test(Chat::class)->assertSet('side', 'chats')
            ->call('selectConversation', $this->group->id)->assertSet('side', 'groups');
        $this->assertSame([$this->group->id], $this->ids($page->get('conversations')));

        $page->call('selectConversation', $this->chat->id)->assertSet('side', 'chats');
        $this->assertNotContains($this->group->id, $this->ids($page->get('conversations')));
        $this->actingAs($this->asha)->get('/chat?conversation=' . $this->group->id)->assertOk()->assertSee('id="sideState" data-side="groups"', false);
    }

    public function test_a_search_finds_chats_groups_and_teams(): void
    {
        $page = Livewire::actingAs($this->asha)->test(Chat::class)->set('conversationSearch', 'office')->assertSee('Results');
        $this->assertEqualsCanonicalizing([$this->group->id, $this->team->id], $this->ids($page->get('conversations')));

        $page->call('selectConversation', $this->group->id)->assertSet('side', 'groups')->assertSet('conversationSearch', '');
        $this->assertSame([$this->group->id], $this->ids($page->get('conversations')));
    }

    public function test_the_menu_counts_groups_with_something_new(): void
    {
        $counts = fn (User $user) => Livewire::actingAs($user)->test(Chat::class)->instance()->sideCounts();
        $this->assertSame(['chats' => 0, 'groups' => 0, 'teams' => 0], $counts($this->asha));

        foreach ([$this->chat, $this->group, $this->group] as $in) Message::create(['conversation_id' => $in->id, 'sender_id' => $this->ravi->id, 'body' => 'Hi']);
        $this->assertSame(['chats' => 1, 'groups' => 1, 'teams' => 0], $counts($this->asha));

        // Muted: only the person who waits to join counts, and only for the group's admin
        DB::table('conversation_user')->updateOrInsert(['conversation_id' => $this->group->id, 'user_id' => $this->asha->id], ['muted_until' => now()->addDay()]);
        $this->assertSame(0, $counts($this->asha)['groups']);
        $new = User::factory()->create(['is_admin' => false, 'account_status' => 'active']);
        DB::table('group_join_requests')->insert(['conversation_id' => $this->group->id, 'user_id' => $new->id, 'created_at' => now()]);
        $this->assertSame(1, $counts($this->asha)['groups']);
        $this->assertSame(0, $counts($this->ravi)['groups']);
    }
}
