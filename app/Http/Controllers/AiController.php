<?php

namespace App\Http\Controllers;

use App\Livewire\Chat\Index as Chat;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\AiProblem;
use App\Models\User;
use App\Services\ChatSummary;
use App\Services\Gemini;
use App\Services\ReplyIdeas;
use App\Services\TaskFinder;
use Illuminate\Support\Facades\Storage;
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

        return $this->answer(fn () => ['text' => $ai->rewrite($data['text'], Gemini::STYLES[$data['style']][1])]);
    }

    /** Speaking instead of typing: the words go into the message box. The recording is not kept. */
    public function dictate(Request $request, Gemini $ai): JsonResponse
    {
        $file = $request->validate(['audio' => Chat::VOICE_RULES], ['audio.*' => 'That recording could not be used. Please try again.'])['audio'];

        return $this->answer(function () use ($file, $ai) {
            $text = $ai->transcribe($file->get(), $this->soundType(Chat::voiceExtension((string) $file->getMimeType())));

            return ['text' => $text !== '' ? $text : throw new AiProblem('No words were heard. Please try again.')];
        });
    }

    private function soundType(string $extension): string
    {
        return ['ogg' => 'audio/ogg', 'm4a' => 'audio/m4a', 'mp3' => 'audio/mp3', 'wav' => 'audio/wav'][$extension] ?? 'audio/webm';
    }

    /** A message in one of my chats. Only I see the translation. */
    public function translate(Request $request, int $message, Gemini $ai): JsonResponse
    {
        $to    = $request->validate(['to' => ['required', 'string', Rule::in(array_keys(Gemini::TO))]])['to'];
        $found = $this->message($request, $message);

        return $this->answer(fn () => ['text' => $ai->rewrite($found->body, Gemini::TO[$to])]);
    }

    /** Suggestions for the task popup. Nothing is saved: the person checks them and presses "Add task". */
    public function task(Request $request, int $message, TaskFinder $finder): JsonResponse
    {
        $found  = $this->message($request, $message);
        $me     = $request->user()->id;
        $people = User::canSignIn()->whereKey([$me, ...$found->conversation->recipientIds($me)])->orderBy('name')->get(['id', 'name']);

        return $this->answer(fn () => ['tasks' => $finder->in($found, $people)]);
    }

    /** Three short answers to pick from. The person checks and sends one. */
    public function replies(Request $request, int $message, ReplyIdeas $ideas): JsonResponse
    {
        $found = $this->message($request, $message);

        return $this->answer(fn () => ['replies' => $ideas->for($found, $request->user()->id)]);
    }

    /** What a part of one of my chats was about. Only I see it, and nothing is saved. */
    public function summary(Request $request, int $conversation, ChatSummary $summary): JsonResponse
    {
        $data = $request->validate([
            'range' => ['required', 'string', Rule::in(array_keys(ChatSummary::RANGES))],
            'from'  => ['required_if:range,new', 'integer', 'min:1'],
        ]);
        $me   = $request->user()->id;
        $chat = Conversation::accepted()->withParticipant($me)->find($conversation);
        abort_unless($chat, 404);

        return $this->answer(fn () => ['summary' => $summary->of($chat, $me, $data['range'], (int) ($data['from'] ?? 0))]);
    }

    /** What is said in a voice message. Written down once, then kept for everyone in the chat who asks. */
    public function voice(Request $request, int $message, Gemini $ai): JsonResponse
    {
        $found = $this->message($request, $message, 'voice');

        return $this->answer(function () use ($found, $ai) {
            if ($found->voice_text !== null) return ['text' => $found->voice_text];

            $audio = Storage::disk(Message::diskFor((string) $found->file_path))->get((string) $found->file_path);
            if (! $audio) throw new AiProblem('This recording is no longer there.');

            $text = $ai->transcribe($audio, $this->soundType(strtolower(pathinfo($found->file_path, PATHINFO_EXTENSION))));
            // Also for copies that were forwarded; not for one deleted meanwhile
            Message::where('file_path', $found->file_path)->toBase()->update(['voice_text' => $text]);

            return ['text' => $text];
        });
    }

    /** A text (or voice message) in one of my chats that I can still see. */
    private function message(Request $request, int $id, string $type = 'text'): Message
    {
        $me    = $request->user()->id;
        $found = Message::fromPeople()->with('conversation')->whereKey($id)->where('type', $type)->notClearedBy($me)
            ->whereHas('conversation', fn ($q) => $q->withParticipant($me))
            ->first();
        abort_unless($found, 404);
        abort_if(mb_strlen($found->body) > Gemini::MAX_LENGTH, 422, 'The message is too long for the AI.');

        return $found;
    }

    private function answer(callable $ask): JsonResponse
    {
        try {
            return response()->json($ask());
        } catch (AiProblem $problem) {
            return response()->json(['message' => $problem->getMessage()], 503);
        }
    }
}
