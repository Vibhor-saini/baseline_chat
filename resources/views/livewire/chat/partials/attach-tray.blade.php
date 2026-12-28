{{-- Files waiting to be sent, in the chat or in a thread. Needs $files, $list (their property) and $remove (the method that takes one out) --}}
@if(count($files))
<div class="attach-tray" wire:key="tray-{{ $list }}" data-tray="{{ $list }}">
  <div class="attach-tray-head">
    <span>{{ count($files) }} {{ count($files) === 1 ? 'file' : 'files' }} ready to send</span>
    @if(count($files) > 1)
    <button type="button" class="attach-tray-clear" wire:click="$set('{{ $list }}', [])">Remove all</button>
    @endif
  </div>
  <div class="attach-tray-list">
    @foreach($files as $i => $file)
    @php
      $fileName  = $file->getClientOriginalName();
      $isImage   = str_starts_with((string) $file->getMimeType(), 'image/');
      $thumbnail = $isImage && $file->isPreviewable() ? $file->temporaryUrl() : null;
      $bytes     = (int) $file->getSize();
      $fileSize  = $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, round($bytes / 1024)) . ' KB';
    @endphp
    <div class="attach-chip" wire:key="{{ $list }}-{{ $i }}-{{ $file->getFilename() }}">
      @if($thumbnail)
        <img src="{{ $thumbnail }}" alt="" class="attach-chip-thumb">
      @else
        <span class="attach-chip-icon" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
        </span>
      @endif
      <span class="attach-chip-text">
        <span class="attach-chip-name" title="{{ $fileName }}">{{ $fileName }}</span>
        <span class="attach-chip-size">{{ $fileSize }}</span>
      </span>
      <button type="button" class="attach-chip-remove" wire:click="{{ $remove }}({{ $i }})" title="Remove" aria-label="Remove {{ $fileName }}">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>
    @endforeach
  </div>
</div>
@endif
