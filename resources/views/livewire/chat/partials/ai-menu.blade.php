{{-- AI for the text in the message box (resources/js/ai.js) --}}
@php
  $item = fn (string $style) => '<button type="button" data-ai="' . $style . '">' . e(\App\Services\Gemini::STYLES[$style][0]) . '</button>';
@endphp
<div class="rich-drop" wire:ignore wire:key="ai-menu">
  <button type="button" class="input-action-btn" id="aiBtn" data-rich-menu="ai" title="Improve or translate with AI" aria-label="Improve or translate with AI" aria-expanded="false" aria-haspopup="true">
    <svg width="20" height="20" aria-hidden="true"><use href="#ic-ai"/></svg>
  </button>
  <div class="rich-menu rich-list ai-menu" hidden>
    {!! $item('improve') !!}
    <p>Tone</p>
    {!! $item('polite') !!}{!! $item('formal') !!}{!! $item('short') !!}
    <p>Translate</p>
    {!! $item('english') !!}{!! $item('hindi') !!}
    <small>Your text is sent to Google Gemini.</small>
  </div>
</div>
