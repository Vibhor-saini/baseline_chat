{{-- Voice message player. The length comes from the message (the recorder's count),
     because recorded WebM files often do not say how long they are. chat.js runs it. --}}
<div class="voice-msg" data-voice-player data-duration="{{ max(1, (int) $message->duration) }}" wire:ignore>
  <button type="button" class="voice-play" aria-label="Play voice message" data-voice-toggle>
    <svg class="voice-icon-play" width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><polygon points="6 4 20 12 6 20 6 4"/></svg>
    <svg class="voice-icon-pause" width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="5" y="4" width="4.5" height="16" rx="1"/><rect x="14.5" y="4" width="4.5" height="16" rx="1"/></svg>
  </button>
  <div class="voice-track" data-voice-track role="slider" tabindex="0"
       aria-label="Voice message position" aria-valuemin="0" aria-valuemax="{{ max(1, (int) $message->duration) }}" aria-valuenow="0">
    <div class="voice-track-fill" data-voice-fill></div>
    <div class="voice-track-knob" data-voice-knob></div>
  </div>
  <span class="voice-time" data-voice-time>{{ $message->durationLabel() }}</span>
  <span class="voice-mic" aria-hidden="true">
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10a7 7 0 0 0 14 0"/><line x1="12" y1="17" x2="12" y2="22"/></svg>
  </span>
  <audio preload="none" src="{{ $message->fileUrl() }}"></audio>
</div>
@if(\App\Services\Gemini::ready())
{{-- What is said in it, written down on request (ai.js) --}}
<div class="voice-text" data-voice-text="{{ $message->id }}" wire:ignore wire:key="voice-text-{{ $message->id }}">
  <button type="button"><svg width="13" height="13" aria-hidden="true"><use href="#ic-ai"/></svg>Show text</button>
  <div class="msg-translation" aria-live="polite" hidden></div>
</div>
@endif
