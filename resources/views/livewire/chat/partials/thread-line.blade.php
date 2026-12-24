{{-- "3 replies" under a message; opens its thread. Needs $id and $about --}}
@php
  $names = array_slice($about['names'], 0, 2);
  $more  = count($about['names']) - count($names);
  $who   = implode($more ? ', ' : ' and ', $names) . ($more ? " and $more more" : '');
@endphp
<button type="button" class="thread-line {{ $about['unread'] ? 'thread-line--new' : '' }}" wire:key="thread-line-{{ $id }}"
        wire:click="openThread({{ $id }})" title="Open thread">
  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
  <b>{{ $about['count'] }} {{ $about['count'] === 1 ? 'reply' : 'replies' }}</b>
  <span>{{ $who }}</span>
  @if($about['unread'])<em>New</em>@endif
</button>
