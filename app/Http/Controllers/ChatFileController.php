<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Models\MessageReport;
use App\Models\ThreadReply;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves photos, files and voice messages sent in groups. They are stored
 * outside the public folder, so only people in the chat can open them.
 */
class ChatFileController extends Controller
{
    public function __invoke(int $message): BinaryFileResponse
    {
        $userId = auth()->id();

        $msg = Message::whereKey($message)          // deleted messages are left out
            ->whereNotNull('file_path')
            ->whereHas('conversation', fn ($q) => $q->withParticipant($userId))
            ->notClearedBy($userId)
            ->first();
        abort_unless($msg, 404);

        return $this->send($msg);
    }

    /** A photo or file sent in a thread, for those who can see the message above it (also a deleted one). */
    public function thread(int $reply): BinaryFileResponse
    {
        $userId = auth()->id();

        $answer = ThreadReply::whereNotNull('file_path')->findOrFail($reply);
        abort_unless(Message::withTrashed()->whereKey($answer->message_id)
            ->whereHas('conversation', fn ($q) => $q->withParticipant($userId))
            ->notClearedBy($userId)
            ->exists(), 404);

        return $this->send($answer);
    }

    /** The file of a reported message, for an admin and only until the report is closed. */
    public function reported(int $report): BinaryFileResponse
    {
        $msg = MessageReport::open()->for(auth()->id())->findOrFail($report)->message;
        abort_unless($msg?->file_path, 404);

        return $this->send($msg);
    }

    private function send(Message|ThreadReply $msg): BinaryFileResponse
    {
        $disk = Storage::disk(Message::diskFor($msg->file_path));
        abort_unless($disk->exists($msg->file_path), 404);

        $name  = str_replace(['/', '\\', '%'], '-', (string) $msg->fileName());
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', Str::ascii($name));

        // response()->file() also answers range requests, needed to seek in a voice message
        return response()->file($disk->path($msg->file_path), [
            'Cache-Control'          => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ])->setContentDisposition('inline', $name, str_replace(['/', '\\', '%'], '-', $ascii));
    }
}
