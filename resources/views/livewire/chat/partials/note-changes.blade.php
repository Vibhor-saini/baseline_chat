{{-- $changes: [['+' or '-', line], …] --}}
<div class="note-changes">
  @forelse($changes as [$sign, $line])
  <p class="{{ $sign === '+' ? 'note-added' : 'note-removed' }}"><span aria-hidden="true">{{ $sign === '+' ? '+' : '−' }}</span><span class="sr-only">{{ $sign === '+' ? 'Added:' : 'Removed:' }}</span>{{ $line === '' ? '(empty line)' : $line }}</p>
  @empty
  <p>No line was changed.</p>
  @endforelse
</div>
