{{-- What a chat was about, by AI. ai.js opens it, asks the server and fills it in --}}
<aside class="find-panel" id="summaryPanel" aria-hidden="true" aria-label="Summary" wire:ignore>
  <div class="thread-head">
    <div class="thread-head-text"><h3>Summary</h3></div>
    <button type="button" class="thread-icon-btn" data-summary-close title="Close" aria-label="Close summary">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
    </button>
  </div>
  <div class="summary-ranges" role="group" aria-label="Which messages">
    @foreach(\App\Services\ChatSummary::RANGES as $range => $label)
    <button type="button" data-summary-range="{{ $range }}" aria-pressed="false" @if($range === 'new') hidden @endif>{{ $label }}</button>
    @endforeach
  </div>
  <p class="find-status" data-summary-status role="status"></p>
  <div class="summary-text" data-summary-text></div>
  <p class="summary-foot">Only you see this. The messages are sent to Google Gemini.</p>
</aside>
