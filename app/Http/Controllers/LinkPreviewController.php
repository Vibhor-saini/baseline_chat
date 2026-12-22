<?php

namespace App\Http\Controllers;

use App\Events\LinkPreviewReady;
use App\Models\Message;
use App\Services\LinkPreviewFetcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Fetches the card for a message's first link. The chat page calls this right
 * after a message with a link is sent or edited, as its own request, so the
 * send itself never waits for another website.
 */
class LinkPreviewController extends Controller
{
    public function store(Request $request, int $message, LinkPreviewFetcher $fetcher): JsonResponse
    {
        $userId = $request->user()->id;

        $msg = Message::whereKey($message)
            ->whereHas('conversation', fn ($q) => $q->where('user_one_id', $userId)->orWhere('user_two_id', $userId))
            ->first();
        abort_unless($msg, 404);

        $before  = $msg->link_preview_id;
        $preview = $fetcher->attachTo($msg);
        $changed = $before !== $msg->link_preview_id;

        if ($changed) {
            try {
                // The other person redraws the message; this page redraws from the reply
                broadcast(new LinkPreviewReady($msg->conversation_id, $msg->id))->toOthers();
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'changed'  => $changed,
            'showable' => (bool) $preview?->isShowable(),
        ]);
    }
}
