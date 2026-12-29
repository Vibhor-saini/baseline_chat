{{--
  A text box with bold, colours, lists and so on (resources/js/rich-text.js).
  $id, $class, $label, $placeholder; $body and $format are the Livewire properties it fills.
--}}
@php
  $button = fn (string $do, string $title, string $icon) => '<button type="button" class="rich-btn" data-rich-do="' . $do . '" title="' . $title . '" aria-label="' . $title . '" aria-pressed="false">'
      . '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $icon . '</svg></button>';
@endphp
<div class="rich-box" data-rich wire:ignore wire:key="rich-{{ $id }}" x-data x-effect="window._richPull($refs.box, $wire, '{{ $body }}', '{{ $format }}')">
  <div class="rich-bar" role="toolbar" aria-label="Formatting">
    {!! $button('bold', 'Bold (Ctrl+B)', '<path stroke-width="2.6" d="M7 4.5h6a3.75 3.75 0 0 1 0 7.5H7zM7 12h7a3.75 3.75 0 0 1 0 7.5H7z"/>') !!}
    {!! $button('italic', 'Italic (Ctrl+I)', '<path d="M10 4.5h8M6 19.5h8M14.5 4.5l-5 15"/>') !!}
    {!! $button('underline', 'Underline (Ctrl+U)', '<path d="M7 4v7a5 5 0 0 0 10 0V4M6 20.5h12"/>') !!}
    {!! $button('strike', 'Strikethrough (Ctrl+Shift+X)', '<path d="M4 12h16M17 7.5C16.5 5.5 14.5 4.5 12 4.5c-3 0-5 1.3-5 3.6 0 1 .4 1.8 1.2 2.400M7 16.5c.5 2 2.5 3 5 3 3 0 5-1.3 5-3.6 0-.6-.1-1.1-.4-1.5"/>') !!}
    <span class="rich-sep"></span>
    {!! $button('ul', 'Bulleted list', '<path d="M9 6h11M9 12h11M9 18h11"/><path stroke-width="3" d="M4.5 6h.01M4.5 12h.01M4.5 18h.01"/>') !!}
    {!! $button('ol', 'Numbered list', '<path d="M10 6h10M10 12h10M10 18h10"/><path stroke-width="1.5" d="M4 4.5 5.2 4v4M3.8 14.5c.1-1.8 2.6-1.6 2.4 0-.1 1-2.4 1.7-2.4 3h2.6"/>') !!}
    <span class="rich-sep"></span>

    <div class="rich-drop">
      <button type="button" class="rich-btn" data-rich-menu="highlight" title="Highlight" aria-label="Highlight" aria-expanded="false" aria-haspopup="true">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 4v5.5l3 3h8l3-3V4M8 12.5V16l8-2v-1.5"/><path stroke-width="3" stroke="#e0b800" d="M5 20.5h14"/></svg>
      </button>
      <div class="rich-menu rich-swatches" hidden>
        @foreach(\App\Services\RichText::HIGHLIGHTS as $name)
        <button type="button" class="rich-swatch rt-h rt-h-{{ $name }}" data-rich-do="highlight" data-value="{{ $name }}" title="{{ ucfirst($name) }}" aria-label="Highlight {{ $name }}">A</button>
        @endforeach
        <button type="button" class="rich-none" data-rich-do="highlight" data-value="">No highlight</button>
      </div>
    </div>
    <div class="rich-drop">
      <button type="button" class="rich-btn" data-rich-menu="colour" title="Text colour" aria-label="Text colour" aria-expanded="false" aria-haspopup="true">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6.5 15.5 5.5-12 5.5 12M8.3 11.5h7.4"/><path stroke-width="3" stroke="#e0455e" d="M5 20.5h14"/></svg>
      </button>
      <div class="rich-menu rich-swatches" hidden>
        @foreach(\App\Services\RichText::COLOURS as $name)
        <button type="button" class="rich-swatch rt-c-{{ $name }}" data-rich-do="colour" data-value="{{ $name }}" title="{{ ucfirst($name) }}" aria-label="Text {{ $name }}">A</button>
        @endforeach
        <button type="button" class="rich-none" data-rich-do="colour" data-value="">Normal colour</button>
      </div>
    </div>
    <div class="rich-drop">
      <button type="button" class="rich-btn" data-rich-menu="size" title="Text size" aria-label="Text size" aria-expanded="false" aria-haspopup="true">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m2 18 3.5-9L9 18M3.2 15h4.600M10.5 18 16 4.5 21.5 18M12.5 13.5h7"/></svg>
      </button>
      <div class="rich-menu rich-list" hidden>
        <button type="button" data-rich-do="size" data-value="lg"><span class="rt-z-lg">Large</span></button>
        <button type="button" data-rich-do="size" data-value="">Normal</button>
        <button type="button" data-rich-do="size" data-value="sm"><span class="rt-z-sm">Small</span></button>
      </div>
    </div>
    <span class="rich-sep"></span>
    {!! $button('quote', 'Quote', '<path d="M10 7c-3 .8-4.5 3-4.5 6v4H10v-4.5H7.5M19 7c-3 .8-4.5 3-4.5 6v4H19v-4.5h-2.5"/>') !!}
    <div class="rich-drop">
      <button type="button" class="rich-btn" data-rich-menu="link" title="Link (Ctrl+K)" aria-label="Link" aria-expanded="false" aria-haspopup="true">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 7.5H7.5a4.5 4.5 0 0 0 0 9H10M14 7.5h2.5a4.5 4.5 0 0 1 0 9H14M8.5 12h7"/></svg>
      </button>
      <div class="rich-menu rich-link" hidden>
        <label>Text to show<input type="text" maxlength="200" autocomplete="off"></label>
        <label>Web address<input type="text" inputmode="url" maxlength="2000" placeholder="https://" autocomplete="off"></label>
        <button type="button" class="rich-link-save" data-rich-link-save>Add link</button>
      </div>
    </div>
    {!! $button('codeblock', 'Code block', '<rect x="3.5" y="3.5" width="17" height="17" rx="3"/><path d="m10 9-3 3 3 3M14 9l3 3-3 3"/>') !!}
    <div class="rich-drop">
      <button type="button" class="rich-btn" data-rich-menu="more" title="More" aria-label="More formatting" aria-expanded="false" aria-haspopup="true">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="19" cy="12" r="1.8"/></svg>
      </button>
      <div class="rich-menu rich-list" hidden>
        <button type="button" data-rich-do="code">Code inside a line</button>
        <button type="button" data-rich-do="clear">Clear formatting</button>
        <button type="button" data-rich-do="undo">Undo</button>
        <button type="button" data-rich-do="redo">Redo</button>
      </div>
    </div>
    @if($id === 'messageInput')
    <button type="button" class="rich-btn rich-discard" data-rich-do="discard" title="Delete what I typed" aria-label="Delete what I typed">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6.5h16M9 6V4.5h6V6M6 6.5l1 13h10l1-13M10 10.5v5.5M14 10.5v5.5"/></svg>
    </button>
    @endif
  </div>
  <div class="rich is-empty {{ $class }}" id="{{ $id }}" x-ref="box" contenteditable="true" role="textbox" aria-multiline="true"
       aria-label="{{ $label }}" data-placeholder="{{ $placeholder }}" spellcheck="true"></div>
</div>
