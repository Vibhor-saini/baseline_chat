<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads a chat as a plain text file, the same messages the person sees
 * in the chat: nothing from before they cleared it, deleted messages shown
 * as deleted, and photos, files and voice messages as a line with a link.
 */
class ChatExportController extends Controller
{
    public function __invoke(int $conversation): StreamedResponse
    {
        $authId = auth()->id();

        $chat = Conversation::whereKey($conversation)
            ->withParticipant($authId)
            ->firstOrFail();

        $chatName = $chat->chatName();
        $title    = $chat->is_group ? 'Group ' : 'Chat with ';

        $clearedUpTo = (int) DB::table('conversation_user')
            ->where('conversation_id', $chat->id)
            ->where('user_id', $authId)
            ->value('last_seen_message_id');

        $fileName = $title . $this->safeFileName($chatName) . ' - ' . now()->format('Y-m-d') . '.txt';

        return response()->streamDownload(function () use ($chat, $clearedUpTo, $title, $chatName) {
            $out = fopen('php://output', 'w');

            // BOM so Notepad and Excel read the emoji and non-English names correctly
            fwrite($out, "\u{FEFF}");
            fwrite($out, "{$title}{$chatName}\r\n");
            if ($chat->is_group) {
                if ($chat->description) fwrite($out, 'Description: ' . str_replace("\n", "\r\n", $chat->description) . "\r\n");
                fwrite($out, 'Members: ' . $chat->members()->orderBy('name')->pluck('name')->implode(', ') . "\r\n");
            }
            fwrite($out, 'Exported by ' . auth()->user()->name . ' on ' . now()->format('j M Y, g:i A')
                . ' (times are ' . config('app.timezone') . ")\r\n\r\n");

            $count = 0;
            Message::withTrashed()
                ->where('conversation_id', $chat->id)
                ->where('id', '>', $clearedUpTo)
                ->with(['sender:id,name', 'replyTo.sender:id,name', 'threadReplies.sender:id,name'])
                ->chunkById(500, function ($messages) use ($out, &$count) {
                    foreach ($messages as $message) {
                        fwrite($out, $this->line($message) . "\r\n");
                        foreach ($message->threadReplies as $reply) {
                            fwrite($out, '    ↳ [' . $reply->created_at->format('d/m/Y, g:i A') . '] ' . ($reply->sender?->name ?? 'Unknown') . ': '
                                . ($reply->file_path ? ($reply->type === 'image' ? '📷 Photo: ' : '📎 File: ') . $reply->fileName() . ' ' . $reply->fileUrl() . ' ' : '')
                                . str_replace(["\r\n", "\n"], "\r\n", $reply->body) . ($reply->edited_at ? ' (edited)' : '') . "\r\n");
                        }
                        $count++;
                    }
                });

            if ($count === 0) fwrite($out, "There are no messages in this chat.\r\n");

            fclose($out);
        }, $fileName, [
            'Content-Type'  => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** "[22/12/2026, 1:05 PM] Asha: Hello" */
    private function line(Message $m): string
    {
        $stamp = '[' . $m->created_at->format('d/m/Y, g:i A') . '] ';
        if ($m->type === 'system') return $stamp . $m->body;   // "Asha added Ravi"

        $stamp .= ($m->sender?->name ?? 'Unknown') . ': ';

        if ($m->deleted_at) return $stamp . 'This message was deleted';

        $parts = [];
        if ($m->forwarded_from_id) $parts[] = '[Forwarded]';

        if ($m->replyTo) {
            $quoted = $m->replyTo->deleted_at ? 'deleted message' : '"' . Str::limit($this->summary($m->replyTo), 60) . '"';
            $parts[] = '(reply to ' . ($m->replyTo->sender?->name ?? 'Unknown') . ': ' . $quoted . ')';
        }

        $parts[] = match ($m->type) {
            'image' => '📷 Photo: ' . $m->fileName() . ' ' . $this->url($m),
            'voice' => '🎤 Voice message (' . $m->durationLabel() . ') ' . $this->url($m),
            'file'  => '📎 File: ' . $m->fileName() . ' ' . $this->url($m),
            'poll'  => '📊 Poll:',
            default => '',
        };
        // Text, or the caption of a photo or file
        if (trim((string) $m->body) !== '') $parts[] = str_replace(["\r\n", "\n"], "\r\n", trim($m->plainBody()));
        if ($m->type === 'poll')  $parts[] = $this->pollResult($m);
        if ($m->edited_at) $parts[] = '(edited)';

        return $stamp . implode(' ', array_filter($parts, fn ($p) => $p !== ''));
    }

    /** "(Pizza: 3, Dosa: 1)" */
    private function pollResult(Message $m): string
    {
        $answers = DB::table('poll_options')
            ->leftJoin('poll_votes', 'poll_votes.option_id', '=', 'poll_options.id')
            ->where('message_id', $m->id)
            ->groupBy('poll_options.id', 'poll_options.text')
            ->orderBy('poll_options.id')
            ->selectRaw('poll_options.text, count(poll_votes.user_id) as votes')
            ->get();

        return '(' . $answers->map(fn ($a) => $a->text . ': ' . $a->votes)->join(', ') . ')';
    }

    private function summary(Message $m): string
    {
        return match ($m->type) {
            'image' => '📷 Photo',
            'voice' => '🎤 Voice message',
            'file'  => '📎 ' . $m->fileName(),
            'poll'  => '📊 ' . preg_replace('/\s+/', ' ', (string) $m->body),
            default => preg_replace('/\s+/', ' ', (string) $m->body),
        };
    }

    private function url(Message $m): string
    {
        return (string) $m->fileUrl();
    }

    /** Keep the download name safe on every system. */
    private function safeFileName(string $name): string
    {
        $clean = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '', $name));
        return $clean !== '' ? Str::limit($clean, 60, '') : 'chat';
    }
}
