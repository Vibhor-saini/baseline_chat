{{-- TOD: the tasks of the day of everyone in the team --}}
@use('App\Models\Tod')
<div class="group-tasks group-notes tod" wire:key="tod-tab-{{ $selectedConversationId }}">

  @if($todTeamId === $selectedConversationId)
  <form wire:submit="saveTod" class="tod-form" wire:key="tod-form" novalidate>
    <div>
      <h3 class="note-title">Your TOD, {{ \Carbon\Carbon::parse($todFormDay)->format('j F') }}</h3>
      <p class="note-hint">Developer: {{ auth()->user()->name }}. The hours of all projects together have to be at least {{ Tod::DAY_HOURS }}.</p>
    </div>

    @foreach($todProjects as $i => $project)
    <div class="tod-card" role="group" aria-label="Project {{ $i + 1 }}" wire:key="tod-project-{{ $i }}">
      <div class="tod-card-head">
        <div class="tod-kinds" role="group" aria-label="How project {{ $i + 1 }} is billed">
          @foreach(Tod::KINDS as $kind => $label)
          <button type="button" wire:click="setTodKind({{ $i }}, '{{ $kind }}')" aria-pressed="{{ $project['kind'] === $kind ? 'true' : 'false' }}">{{ $label }}</button>
          @endforeach
        </div>
        @if(count($todProjects) > 1)
        <button type="button" class="note-btn" wire:click="removeTodProject({{ $i }})" aria-label="Remove project {{ $i + 1 }}">Remove</button>
        @endif
      </div>

      @foreach(Tod::parts(fn ($field) => Tod::asks($project['kind'], $field)) as $part => $fields)
      <div class="tod-fields" wire:key="tod-{{ $i }}-part-{{ $part }}">
        @foreach($fields as $field)
        @php $label = Tod::FIELDS[$field][0]; $key = "todProjects.$i.$field"; $id = "tod-$i-$field"; $isTask = str_ends_with($field, '_task'); @endphp
        <div class="tod-field {{ $isTask ? 'tod-field--wide' : '' }}" wire:key="{{ $id }}">
          <label for="{{ $id }}">{{ $label }}@if(Tod::isExtra($project['kind'], $field)) <span>(if any)</span>@endif</label>
          @if($isTask)
          <textarea id="{{ $id }}" wire:model="{{ $key }}" rows="2" maxlength="1000" @error($key) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror></textarea>
          @else
          <input id="{{ $id }}" type="text" wire:model="{{ $key }}" maxlength="100" autocomplete="off"
                 @if(str_ends_with($field, '_hours')) inputmode="decimal" placeholder="4.5" @elseif($field === 'offline_project' && $project['kind'] === 'both') placeholder="Empty = same project" @endif
                 @error($key) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror>
          @endif
          @error($key) <p class="note-error" id="{{ $id }}-error">{{ $message }}</p> @enderror
        </div>
        @endforeach
      </div>
      @endforeach
    </div>
    @endforeach

    <p class="tod-total" x-data="{ get hours() {
          const n = (v) => parseFloat(String(v ?? '').replace(',', '.')) || 0;
          return Math.round(Object.values($wire.todProjects).reduce((sum, p) => sum + n(p.offline_hours) + (p.kind === 'offline' ? 0 : n(p.online_hours)), 0) * 100) / 100;
        } }" :class="hours >= {{ Tod::DAY_HOURS }} && 'tod-total--ok'">Total: <strong x-text="hours"></strong> of {{ Tod::DAY_HOURS }} hours</p>
    @error('todProjects') <p class="note-error" role="alert">{{ $message }}</p> @enderror

    <div class="note-btns">
      <button type="submit" class="announce-post-btn tasks-new" wire:loading.attr="disabled" wire:target="saveTod">Save TOD</button>
      @if(count($todProjects) < Tod::MAX_PROJECTS)<button type="button" class="note-btn" wire:click="addTodProject">Add another project</button>@endif
      <button type="button" class="note-btn" wire:click="closeTodForm">Cancel</button>
    </div>
  </form>

  @else
  @php
    ['day' => $day, 'mine' => $mine, 'all' => $tods, 'missing' => $missing] = $this->tods;
    $date = \Carbon\Carbon::parse($day); $today = $day === Tod::today();
  @endphp
  <div class="group-tasks-head" wire:key="tod-head">
    <div class="tod-days">
      <button type="button" class="note-btn" wire:click="showTodDay('{{ $date->copy()->subDay()->format('Y-m-d') }}')" aria-label="Day before">‹</button>
      <input type="date" class="tod-date" wire:model.live.debounce.600ms="todDate" max="{{ Tod::today() }}" aria-label="Show the TOD of this day">
      <button type="button" class="note-btn" wire:click="showTodDay('{{ $date->copy()->addDay()->format('Y-m-d') }}')" aria-label="Day after" @disabled($today)>›</button>
      @unless($today)<button type="button" class="note-btn" wire:click="showTodDay('')">Today</button>@endunless
    </div>
    @if($today)
    <button type="button" class="announce-post-btn tasks-new" wire:click="openTodForm">{{ $mine ? 'Change my TOD' : 'Add my TOD' }}</button>
    @endif
  </div>

  <h3 class="note-title tod-day" wire:key="tod-day">{{ $today ? 'Today, ' : '' }}{{ $date->format($date->isCurrentYear() ? 'l, j F' : 'l, j F Y') }}</h3>
  @if($missing)<p class="note-meta tod-missing" wire:key="tod-missing">Not added yet: {{ implode(', ', $missing) }}</p>@endif

  @forelse($tods as $tod)
  @php $online = $tod->hours('online'); $offline = $tod->hours('offline'); @endphp
  <article class="tod-card" wire:key="tod-{{ $tod->id }}">
    <header class="tod-card-head">
      <h3>{{ $tod->user->name }}{{ $tod->user_id === auth()->id() ? ' (You)' : '' }}</h3>
      <p>{{ implode(' · ', array_filter([$online ? "Online {$online}h" : null, $offline ? "Offline {$offline}h" : null, $tod->created_at->format('g:i A')])) }}</p>
    </header>
    @foreach($tod->projects as $project)
    <div class="tod-project">
      <span class="tod-kind">{{ Tod::KINDS[$project['kind']] }}</span>
      @foreach(Tod::parts(fn ($field) => isset($project[$field])) as $fields)
      <dl>
        @foreach($fields as $field)
        <div><dt>{{ Tod::FIELDS[$field][0] }}</dt><dd>{{ $project[$field] }}</dd></div>
        @endforeach
      </dl>
      @endforeach
    </div>
    @endforeach
  </article>
  @empty
  <div class="pending-empty" wire:key="tod-empty">
    <h3>No TOD {{ $today ? 'yet' : 'on this day' }}</h3>
    @if($today)<p>Add what you work on today. Everyone in the team sees it.</p>@endif
  </div>
  @endforelse
  @endif
</div>
