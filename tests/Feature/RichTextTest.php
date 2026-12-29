<?php

namespace Tests\Feature;

use App\Livewire\Chat\Index as Chat;
use App\Events\MessageEdited;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\RichText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\TestCase;

/** Bold, colours, lists and code in chat messages. */
class RichTextTest extends TestCase
{
    use RefreshDatabase;

    private User $me;
    private User $asha;
    private Conversation $chat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->me   = User::factory()->create(['name' => 'Me', 'account_status' => 'active']);
        $this->asha = User::factory()->create(['name' => 'Asha', 'account_status' => 'active']);
        $this->chat = $this->chatWith($this->asha);
    }

    private function chatWith(User $other): Conversation
    {
        return Conversation::create(['user_one_id' => $this->me->id, 'user_two_id' => $other->id, 'status' => 'accepted', 'last_message_at' => now()]);
    }

    private function open()
    {
        return Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $this->chat->id);
    }

    private function html(string $text, array $format): string
    {
        return RichText::html($text, RichText::clean(json_encode($format), $text));
    }

    public function test_a_formatted_message_is_sent_and_shown_and_its_text_stays_plain(): void
    {
        $this->open()->set('body', 'Meeting at 5, be on time')
            ->set('bodyFormat', json_encode(['m' => [[11, 12, 'b'], [14, 24, 'c', 'red']]]))->call('sendMessage')
            ->assertSet('body', '')->assertSet('bodyFormat', '')
            ->assertSeeHtml('Meeting at <strong>5</strong>, <span class="rt-c rt-c-red">be on time</span>');

        $this->assertSame('Meeting at 5, be on time', Message::first()->body);
        // Without any formatting nothing is stored
        $this->open()->set('body', 'plain')->call('sendMessage');
        $this->assertNull(Message::latest('id')->first()->body_format);
    }

    public function test_every_kind_of_formatting(): void
    {
        $this->assertSame('<strong><em><u><s>ab</s></u></em></strong>', $this->html('ab', ['m' => [[0, 2, 'b'], [0, 2, 'i'], [0, 2, 'u'], [0, 2, 's']]]));
        // Pieces that cross each other, and letters that take more than one byte
        $this->assertSame('<strong>न</strong><strong><em>म</em></strong><em>😀</em>x', $this->html('नम😀x', ['m' => [[0, 2, 'b'], [1, 3, 'i']]]));
        $this->assertSame('<span class="rt-h rt-h-yellow"><span class="rt-c rt-c-blue">a</span></span>', $this->html('a', ['m' => [[0, 1, 'c', 'blue'], [0, 1, 'h', 'yellow']]]));
        $this->assertSame("Buy\n<ul class=\"rt-ul\"><li>tea</li><li><strong>milk</strong></li></ul>bye\nbye",
            str_replace("Buy<ul", "Buy\n<ul", $this->html("Buy\ntea\nmilk\nbye\nbye", ['m' => [[8, 12, 'b']], 'l' => [1 => 'ul', 2 => 'ul']])));
        $this->assertSame('<ol class="rt-ol"><li>a</li></ol><blockquote class="rt-quote">b</blockquote>', $this->html("a\nb", ['l' => [0 => 'ol', 1 => 'quote']]));
        $this->assertSame("<pre class=\"rt-code\">if (a) {\n  http://x.test\n}</pre>", (new Message(['body' => "if (a) {\n  http://x.test\n}", 'body_format' => ['l' => ['code', 'code', 'code'], 'm' => [[0, 2, 'b']]]]))->bodyHtml());
        $this->assertStringContainsString('href="https://a.test/?x=1&amp;y=2"', $this->html('here', ['m' => [[0, 4, 'a', 'https://a.test/?x=1&y=2']]]));
    }

    public function test_nothing_dangerous_gets_through(): void
    {
        $text = '<img src=x onerror=alert(1)>';
        $this->assertSame('<strong>&lt;img src=x onerror=alert(1)&gt;</strong>', $this->html($text, ['m' => [[0, 999, 'b']]]));

        foreach ([
            [0, 4, 'a', 'javascript:alert(1)'], [0, 4, 'a', 'https://x.test/" onclick="alert(1)'], [0, 4, 'a', "https://x.test\n"],
            [0, 4, 'c', 'red" onclick="x'], [0, 4, 'h', 'teal'], [0, 4, 'z', 'huge'], [0, 4, 'script'], [0, 4, 'c', ['red']],
            [4, 2, 'b'], [50, 60, 'b'], ['0', '4', 'b'], 'b', [],
        ] as $mark) $this->assertNull(RichText::clean(json_encode(['m' => [$mark]]), $text), json_encode($mark));

        $this->assertNull(RichText::clean(json_encode(['l' => [0 => 'script', 9 => 'ul', 'x' => 'ul']]), $text));
        foreach (['', 'nonsense', '5', '"b"', '{"m":5,"l":7}', str_repeat(' ', 100001)] as $json) $this->assertNull(RichText::clean($json, $text));
    }

    public function test_spaces_around_the_text_do_not_move_the_formatting(): void
    {
        [$body, $format] = RichText::trimmed("\n  é hello \nitem\n", json_encode(['m' => [[0, 4, 'i'], [5, 10, 'b']], 'l' => [2 => 'ul', 3 => 'ul']]));
        $this->assertSame("é hello \nitem", $body);
        $this->assertSame(['m' => [[0, 1, 'i'], [2, 7, 'b']], 'l' => [1 => 'ul']], $format);
    }

    public function test_names_and_links_still_work_inside_formatting(): void
    {
        $message = new Message(['body' => 'é @Asha see https://a.test/x ok', 'body_format' => ['m' => [[0, 31, 'b']]]]);
        $html = $message->bodyHtml([$this->asha->id => 'Asha'], $this->asha->id);
        $this->assertStringContainsString('<span class="msg-mention msg-mention--me"><strong>@Asha</strong></span>', $html);
        $this->assertStringContainsString('href="https://a.test/x"', $html);
        $this->assertSame('é @Asha see https://a.test/x ok', strip_tags($html));
    }

    public function test_editing_keeps_and_changes_the_formatting(): void
    {
        Event::fake([MessageEdited::class]);
        $this->open()->set('body', 'abc')->set('bodyFormat', '{"m":[[0,1,"b"]]}')->call('sendMessage');
        $message = Message::first();

        $page = $this->open()->call('startEdit', $message->id)->assertSet('editFormat', '{"m":[[0,1,"b"]]}')
            ->set('editBody', 'abcd')->set('editFormat', '{"m":[[1,2,"i"]]}')->call('updateMessage')->assertSeeHtml('a<em>b</em>cd');
        $this->assertSame(['m' => [[1, 2, 'i']]], $message->fresh()->body_format);
        Event::assertDispatched(MessageEdited::class, fn ($e) => $e->broadcastWith()['formatted'] === true);

        $page->call('startEdit', $message->id)->set('editFormat', '')->call('updateMessage');
        $this->assertNull($message->fresh()->body_format);
    }

    public function test_a_draft_keeps_its_formatting(): void
    {
        $other = $this->chatWith(User::factory()->create(['account_status' => 'active']));
        $page  = $this->open()->set('body', 'half')->set('bodyFormat', '{"m":[[0,4,"b"]]}')->call('saveDraft');
        // Only the look changes
        $page->set('bodyFormat', '{"m":[[0,4,"i"]]}')->call('selectConversation', $other->id)->assertSet('body', '')->assertSet('bodyFormat', '');

        $this->open()->assertSet('body', 'half')->assertSet('bodyFormat', '{"m":[[0,4,"i"]]}')->call('sendMessage');
        $this->assertSame(['m' => [[0, 4, 'i']]], Message::first()->body_format);
        $this->assertSame(0, DB::table('conversation_user')->whereNotNull('draft_format')->count());
    }

    public function test_forward_copy_and_export(): void
    {
        $this->open()->set('body', "List\none\ntwo\nsite")
            ->set('bodyFormat', json_encode(['m' => [[0, 4, 'b'], [13, 17, 'a', 'https://a.test']], 'l' => [1 => 'ol', 2 => 'ol']]))->call('sendMessage');
        $message = Message::first();
        $this->assertSame("List\n1. one\n2. two\nsite (https://a.test)", $message->plainBody());

        $to = $this->chatWith(User::factory()->create(['account_status' => 'active']));
        $this->open()->call('forwardMessageDirect', $message->id, $to->id);
        $this->assertSame($message->body_format, Message::latest('id')->first()->body_format);
        Livewire::actingAs($this->me)->test(Chat::class)->call('selectConversation', $to->id)->assertSeeHtml('<strong>List</strong><ol class="rt-ol">');

        $export = $this->actingAs($this->me)->get(route('chat.export', $this->chat))->streamedContent();
        $this->assertStringContainsString("List\r\n1. one\r\n2. two\r\nsite (https://a.test)", $export);
    }
}
