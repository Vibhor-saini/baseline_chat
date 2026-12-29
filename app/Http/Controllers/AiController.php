<?php

namespace App\Http\Controllers;

use App\Models\Message;
use App\Services\AiProblem;
use App\Services\Gemini;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The AI buttons of the chat page. Its own requests, so that the chat never waits for the AI. */
class AiController extends Controller
{
    /** A message that is being written. Nothing is saved or sent to anybody else. */
    public function write(Request $request, Gemini $ai): JsonResponse
    {
        $data = $request->validate([
            'text'  => ['required', 'string', 'max:' . Gemini::MAX_LENGTH],
            'style' => ['required', 'string', Rule::in(array_keys(Gemini::STYLES))],
        ], [
            'text.required' => 'Write a message first.',
            'text.max'      => 'The message is too long for the AI.',
        ]);

        return $this->answer(fn () => $ai->rewrite($data['text'], Gemini::STYLES[$data['style']][1]));
    }

    /** A message in one of my chats. Only I see the translation. */
    public function translate(Request $request, int $message, Gemini $ai): JsonResponse
    {
        $to = $request->validate(['to' => ['required', 'string', Rule::in(array_keys(Gemini::TO))]])['to'];
        $me = $request->user()->id;

        $found = Message::fromPeople()->whereKey($message)->where('type', 'text')->notClearedBy($me)
            ->whereHas('conversation', fn ($q) => $q->withParticipant($me))
            ->first();
        abort_unless($found, 404);

        if (mb_strlen($found->body) > Gemini::MAX_LENGTH) {
            return response()->json(['message' => 'The message is too long for the AI.'], 422);
        }

        return $this->answer(fn () => $ai->rewrite($found->body, Gemini::TO[$to]));
    }

    private function answer(callable $ask): JsonResponse
    {
        try {
            return response()->json(['text' => $ask()]);
        } catch (AiProblem $problem) {
            return response()->json(['message' => $problem->getMessage()], 503);
        }
    }
}
