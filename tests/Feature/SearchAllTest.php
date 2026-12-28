<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ThreadReply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class SearchAllTest extends TestCase
{
    use RefreshDatabase;

    private User $asha;
    private User $ravi;
    private User $meena;
    private Conversation $direct;   // Asha and Ravi
    private Conversation $group;    // Asha, Ravi and Meena
    private Conversation $private;  // Ravi and Meena, not Asha

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2026-12-28 12:00');

        [$this->asha, $this->ravi, $this->meena] = array_map(
            fn ($name) => User::factory()->create(['name' => $name, 'account_status' => 'active']), ['Asha', 'Ravi', 'Meena']);
        $this->direct  = $this->chat($this->ravi, $this->asha);
        $this->private = $this->chat($this->ravi, $this->meena);
        $this->group   = Conversation::create(['is_group' => true, 'name' => 'Office', 'created_by' => $this->ravi->id, 'status' => 'accepted', 'last_message_at' => now()]);
        $this->group->members()->attach([$this->ravi->id => ['role' => 'admin'], $this->asha->id => ['role' => 'member'], $this->meena->id => ['role' => 'member']]);
    }

    private function chat(User $one, User $two, string $status = 'accepted'): Conversation
    {
        return Conversation::create(['user_one_id' => $one->id, 'user_two_id' => $two->id, 'status' => $status, 'last_message_at' => now()]);
    }

    private function say(Conversation $chat, User $by, ?string $body, array $more = []): Message
    {
        return Message::create($more + ['conversation_id' => $chat->id, 'sender_id' => $by->id, 'body' => $body, 'type' => 'text']);
    }

    /** Ids found by Asha, newest first; a thread reply as "r5". */
    private function found(array $find): ?array
    {
        $page = Livewire::actingAs($this->asha)->test(Chat::class)->call('openSearch');
        foreach ($find as $field => $value) $page->set("find.$field", $value);
        $found = $page->instance()->found();

        return $found === null ? null : array_map(fn ($row) => $row['reply'] ? 'r' . $row['reply']->id : $row['message']->id, $found['rows']);
    }

    public function test_it_finds_words_in_all_my_chats_and_not_in_those_of_others(): void
    {
        $one = $this->say($this->direct, $this->ravi, 'The invoice is ready');
        $this->travel(1)->minutes();
        $two = $this->say($this->group, $this->meena, 'Which INVOICE?');
        $this->say($this->private, $this->ravi, 'Do not tell Asha about the invoice');
        $this->say($this->chat($this->meena, $this->asha, 'pending'), $this->meena, 'invoice in a request');
        $this->say($this->group, $this->ravi, 'Ravi added invoice', ['type' => 'system']);
        $this->say($this->group, $this->ravi, 'deleted invoice')->delete();

        $this->assertSame([$two->id, $one->id], $this->found(['text' => 'invoice']));
        $this->assertSame([], $this->found(['text' => 'invoice', 'chat' => (string) $this->private->id]));
    }

    public function test_every_word_has_to_be_there_and_signs_are_taken_as_they_are(): void
    {
        $both = $this->say($this->direct, $this->ravi, 'Report for the client, 50% done');
        $this->say($this->direct, $this->ravi, 'Report number 501');

        $this->assertSame([$both->id], $this->found(['text' => 'client report']));
        $this->assertSame([$both->id], $this->found(['text' => '50%']));
        $this->assertSame([], $this->found(['text' => 'rep_rt']));
        $this->assertSame([], $this->found(['text' => 'rep!']));
    }

    public function test_nothing_is_searched_until_there_is_something_to_search_for(): void
    {
        $this->say($this->direct, $this->ravi, 'aaa');

        $this->assertNull($this->found([]));
        $this->assertNull($this->found(['text' => 'a']));
        $this->assertNull($this->found(['when' => 'dates']));
        $this->assertCount(1, $this->found(['text' => 'aa']));
    }

    public function test_filters_for_person_chat_and_date(): void
    {
        $this->travelTo('2026-12-01 23:30');
        $old = $this->say($this->direct, $this->ravi, 'old plan');
        $this->travelTo('2026-12-20 09:00');
        $older = $this->say($this->group, $this->ravi, 'middle plan');
        $this->travelTo('2026-12-28 09:00');
        $mine = $this->say($this->group, $this->asha, 'new plan');

        $this->assertSame([$older->id, $old->id], $this->found(['from' => (string) $this->ravi->id]));
        $this->assertSame([$mine->id], $this->found(['from' => 'me']));
        $this->assertSame([$mine->id, $older->id], $this->found(['chat' => (string) $this->group->id, 'text' => 'plan']));
        $this->assertSame([$mine->id], $this->found(['when' => 'today']));
        $this->assertSame([$mine->id], $this->found(['when' => 'week']));
        $this->assertSame([$mine->id, $older->id, $old->id], $this->found(['when' => 'month']));
        // Both days are included
        $this->assertSame([$older->id, $old->id], $this->found(['when' => 'dates', 'since' => '2026-12-01', 'until' => '2026-12-20']));
        $this->assertSame([$old->id], $this->found(['when' => 'dates', 'until' => '2026-12-01']));
    }

    public function test_filter_for_type_and_file_names(): void
    {
        $file  = fn ($name, $type = 'file') => $this->say($this->direct, $this->ravi, null, ['type' => $type, 'file_path' => 'chat-files/x' . $name, 'file_name' => $name])->id;
        $pdf   = $file('Budget 2026.PDF');
        $sheet = $file('budget.xlsx');
        $photo = $file('budget.png', 'image');
        $voice = $file('Voice message.webm', 'voice');
        $link  = $this->say($this->direct, $this->ravi, 'see https://example.com')->id;

        $this->assertSame([$photo, $sheet, $pdf], $this->found(['text' => 'budget']));
        $this->assertSame([$pdf], $this->found(['type' => 'pdf']));
        $this->assertSame([$sheet], $this->found(['type' => 'excel']));
        $this->assertSame([$sheet, $pdf], $this->found(['type' => 'file']));
        $this->assertSame([$photo], $this->found(['type' => 'image']));
        $this->assertSame([$voice], $this->found(['type' => 'voice']));
        $this->assertSame([$link], $this->found(['type' => 'link']));
        $this->assertSame([], $this->found(['text' => 'voice message']));
    }

    public function test_thread_replies_are_found_and_open_in_their_thread(): void
    {
        $root  = $this->say($this->group, $this->ravi, 'Where do we eat?');
        $reply = ThreadReply::create(['message_id' => $root->id, 'sender_id' => $this->meena->id, 'body' => 'The pizza place']);
        ThreadReply::create(['message_id' => $root->id, 'sender_id' => $this->meena->id, 'body' => 'pizza again'])->delete();
        for ($i = 0; $i < 60; $i++) ThreadReply::create(['message_id' => $root->id, 'sender_id' => $this->ravi->id, 'body' => "answer $i"]);

        $this->assertSame(['r' . $reply->id], $this->found(['text' => 'pizza']));
        $this->assertSame([], $this->found(['text' => 'pizza', 'type' => 'image']));

        // An old answer is loaded too, although only the newest 50 show at first
        Livewire::actingAs($this->asha)->test(Chat::class)->call('openSearch', 'pizza')
            ->assertSee('in a thread in')
            ->call('openThreadOf', $root->id, $reply->id)
            ->assertDispatched('thread-opened', replyId: $reply->id)
            ->assertSet('activeScreen', 'chat')->assertSee('The pizza place');

        // Still there when the message above it is deleted, gone after leaving the group
        $root->delete();
        $this->assertSame(['r' . $reply->id], $this->found(['text' => 'pizza']));
        $this->group->removeMember($this->asha->id);
        $this->assertSame([], $this->found(['text' => 'pizza']));
    }

    public function test_messages_cleared_with_delete_chat_stay_hidden(): void
    {
        $old = $this->say($this->group, $this->ravi, 'secret plan');
        ThreadReply::create(['message_id' => $old->id, 'sender_id' => $this->ravi->id, 'body' => 'secret answer']);
        DB::table('conversation_user')->insert(['conversation_id' => $this->group->id, 'user_id' => $this->asha->id, 'last_seen_message_id' => $old->id]);
        $new = $this->say($this->group, $this->ravi, 'secret party');

        $this->assertSame([$new->id], $this->found(['text' => 'secret']));
    }

    public function test_the_lists_offer_only_my_chats_and_people(): void
    {
        $kabir = User::factory()->create(['name' => 'Kabir', 'account_status' => 'active']);
        $this->say($this->chat($kabir, $this->ravi), $kabir, 'hello');
        $this->say($this->direct, $this->ravi, 'hi');
        $page = Livewire::actingAs($this->asha)->test(Chat::class)->call('openSearch')->instance();

        $own  = Conversation::selfChatOf($this->asha->id);
        $this->assertSame([$own->id => 'Asha (You)', $this->group->id => 'Office', $this->direct->id => 'Ravi'], $page->findChats());
        $this->assertSame([$this->ravi->id => 'Ravi'], $page->findPeople());
    }

    public function test_words_are_marked_safely_and_long_texts_start_near_the_word(): void
    {
        $this->say($this->direct, $this->ravi, '<b>bold</b> & invoice');
        $this->say($this->direct, $this->ravi, str_repeat('word ', 200) . 'needle at the end');
        $page = Livewire::actingAs($this->asha)->test(Chat::class);

        $page->call('openSearch', 'invoice')->assertSeeHtml('&lt;b&gt;bold&lt;/b&gt; &amp; <mark>invoice</mark>');
        $page->call('openSearch', 'needle')->assertSeeHtml('<mark>needle</mark> at the end');
        // "amp" is not found inside "&amp;"
        $page->call('openSearch', 'amp invoice')->assertSee('Nothing found');
    }

    public function test_show_more_and_clear(): void
    {
        for ($i = 0; $i < 35; $i++) $this->say($this->direct, $this->ravi, "tea $i");

        $page = Livewire::actingAs($this->asha)->test(Chat::class)->call('openSearch', 'tea')->assertSee('35 results')->assertSee('Show more');
        $this->assertCount(30, $page->instance()->found()['rows']);
        $page->call('showMoreFound')->assertDontSee('Show more');
        $this->assertCount(35, $page->instance()->found()['rows']);
        // A new search starts at the top again
        $page->set('find.from', 'me')->assertSet('findShown', 30)->assertSee('Nothing found');
        $page->call('clearFind')->assertSet('find.text', '')->assertSee('What are you looking for?');
    }

    public function test_odd_values_from_the_browser_do_no_harm(): void
    {
        $this->say($this->direct, $this->ravi, 'hello');

        $this->assertNull($this->found(['type' => 'system', 'when' => 'x', 'chat' => 'abc']));
        $this->assertNull($this->found(['when' => 'dates', 'since' => 'nonsense']));
        Livewire::actingAs($this->asha)->test(Chat::class)->call('openSearch')->set('find', ['text' => ['a'], 'other' => 1])->assertOk();
    }

    public function test_the_chat_list_search_offers_to_search_all_messages(): void
    {
        Livewire::actingAs($this->asha)->test(Chat::class)->assertDontSee('Search all messages for')
            ->set('conversationSearch', 'invoice')->assertSee('Search all messages for')
            ->call('openSearch', 'invoice')->assertSet('activeScreen', 'search')->assertSet('find.text', 'invoice');
    }
}
