{{-- TOD: the tasks of the day of everyone in the team --}}
@use('App\Models\Tod')
<div class="group-tasks group-notes tod" wire:key="tod-tab-{{ $selectedConversationId }}">

  @if($todTeamId === $selectedConversationId)
  <form wire:submit="saveTod" class="tod-form" wire:key="tod-form" novalidate>
    <div>
      <h3 class="note-title">{{ $todForTeam ? 'Team TOD' : 'Your TOD' }}, {{ \Carbon\Carbon::parse($todFormDay)->format('j F') }}</h3>
      @if($todForTeam)
      <p class="note-hint">Choose your people and write everyone's TOD here. The hours of each person have to be at least {{ Tod::DAY_HOURS }}.</p>
      @else
      <p class="note-hint">Developer: {{ auth()->user()->name }}. The hours of all projects together have to be at least {{ Tod::DAY_HOURS }}.</p>
      @endif
    </div>

    @php $picked = $this->todPicked(); $choices = $this->todChoices; @endphp
    @if($todForTeam)
    <div class="tod-picks" role="group" aria-label="People">
      @foreach($choices as $id => $person)
      <button type="button" wire:click="toggleTodPerson({{ $id }})" wire:key="tod-pick-{{ $id }}" aria-pressed="{{ in_array($id, $picked, true) ? 'true' : 'false' }}">{{ $person['name'] }}{{ $id === auth()->id() ? ' (You)' : '' }}@if($person['added']) <small>{{ $person['by'] ? 'added by ' . $person['by'] : 'has a TOD' }}</small>@endif</button>
      @endforeach
      @if(array_filter($choices, fn ($person, $id) => $person['missing'] && ! in_array($id, $picked, true), ARRAY_FILTER_USE_BOTH))
      <button type="button" class="tod-pick-all" wire:click="pickMissingTodPeople">Choose all who have none</button>
      @endif
    </div>
    @endif

    @if($todForTeam && count($choices) < 2)<p class="note-hint">Nobody works under you in this team yet. An admin chooses them under Admin, Teams, People.</p>@endif
    @if($todForTeam && ! $picked)<p class="note-hint">Nobody is chosen yet.</p>@endif
    <div @class(['tod-people', 'tod-card tod-sheet' => $todForTeam && $picked])>
    @foreach($picked as $personId)
    <section class="tod-person" wire:key="tod-person-{{ $personId }}">
    @if($todForTeam)
    <div class="tod-card-head">
      <h3>{{ $choices[$personId]['name'] ?? 'Someone who left' }}{{ $personId === auth()->id() ? ' (You)' : '' }}</h3>
      <button type="button" class="note-btn" wire:click="toggleTodPerson({{ $personId }})">Take out</button>
    </div>
    @endif
    @php $projects = $this->todProjectsOf($personId); $number = 0; @endphp
    @foreach($projects as $i => $project)
    @php $number++; @endphp
    <div class="tod-card" role="group" aria-label="Project {{ $number }}" wire:key="tod-project-{{ $i }}">
      <div class="tod-card-head">
        <div class="tod-kinds" role="group" aria-label="How project {{ $number }} is billed">
          @foreach(Tod::KINDS as $kind => $label)
          <button type="button" wire:click="setTodKind({{ $i }}, '{{ $kind }}')" aria-pressed="{{ $project['kind'] === $kind ? 'true' : 'false' }}">{{ $label }}</button>
          @endforeach
        </div>
        @if(count($projects) > 1)
        <button type="button" class="note-btn" wire:click="removeTodProject({{ $i }})" aria-label="Remove project {{ $number }}">Remove</button>
        @endif
      </div>

      @foreach(Tod::parts($project['kind']) as $part => $fields)
      <div class="tod-fields" wire:key="tod-{{ $i }}-part-{{ $part }}">
        @foreach($fields as $field)
        @php $label = Tod::FIELDS[$field][0]; $key = "todProjects.$i.$field"; $id = "tod-$i-$field"; $isLong = Tod::isLong($field); @endphp
        <div class="tod-field {{ $isLong ? 'tod-field--wide' : '' }}" wire:key="{{ $id }}">
          <label for="{{ $id }}">{{ $label }}@if(Tod::isExtra($project['kind'], $field)) <span>(if any)</span>@endif</label>
          @if($isLong)
          <textarea id="{{ $id }}" wire:model="{{ $key }}" rows="2" maxlength="1000" @if($field === 'note') placeholder="Anything the team should know, such as: the client put the work on hold" @endif @error($key) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror></textarea>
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
          return Math.round(Object.values($wire.todProjects).filter((p) => p.for == {{ $personId }}).reduce((sum, p) => sum + n(p.offline_hours) + (p.kind === 'offline' ? 0 : n(p.online_hours)), 0) * 100) / 100;
        } }" :class="hours >= {{ Tod::DAY_HOURS }} && 'tod-total--ok'">Total: <strong x-text="hours"></strong> of {{ Tod::DAY_HOURS }} hours</p>
    @if($todForTeam)
    @error("todPerson.$personId") <p class="note-error" role="alert">{{ $message }}</p> @enderror
    @if(count($projects) < Tod::MAX_PROJECTS)<button type="button" class="note-btn" wire:click="addTodProject({{ $personId }})">Add another project</button>@endif
    @endif
    </section>
    @endforeach
    @if($todForTeam && $picked)
    <div class="tod-foot">
      <div class="tod-field">
        <label for="tod-team-note">Please note <span>(if any, for the whole team)</span></label>
        <textarea id="tod-team-note" wire:model="todTeamNote" rows="2" maxlength="1000" placeholder="Such as: we need 3 new online projects" @error('todTeamNote') aria-invalid="true" @enderror></textarea>
        @error('todTeamNote') <p class="note-error">{{ $message }}</p> @enderror
      </div>
      <p class="tod-billing" x-data="{ get hours() {
            const on = Object.values($wire.todPeople).filter((p) => p.on).map((p) => String(p.id));
            return Math.round(Object.values($wire.todProjects).filter((p) => on.includes(String(p.for)) && p.kind !== 'offline').reduce((sum, p) => sum + (parseFloat(String(p.online_hours ?? '').replace(',', '.')) || 0), {{ $this->todOtherOnlineHours() }}) * 100) / 100;
          } }">Total online billing: <strong><span x-text="hours"></span> hours</strong></p>
    </div>
    @endif
    </div>
    @error('todProjects') <p class="note-error" role="alert">{{ $message }}</p> @enderror
    @if($todForTeam && $errors->any())
    @php $wrong = array_filter($picked, fn ($id) => $errors->has("todPerson.$id") || array_filter(array_keys($this->todProjectsOf($id)), fn ($i) => $errors->has("todProjects.$i.*"))); @endphp
    @if($wrong)<p class="note-error" role="alert">Not saved yet. Please check: {{ implode(', ', array_map(fn ($id) => $choices[$id]['name'] ?? 'someone who left', $wrong)) }}.</p>@endif
    @endif

    <div class="note-btns">
      <button type="submit" class="announce-post-btn tasks-new" wire:loading.attr="disabled" wire:target="saveTod">{{ $todForTeam ? 'Save everyone' : 'Save TOD' }}</button>
      @if(! $todForTeam && count($todProjects) < Tod::MAX_PROJECTS)<button type="button" class="note-btn" wire:click="addTodProject">Add another project</button>@endif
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
    <div class="note-btns">
      <a href="{{ route('tod.report') }}" wire:navigate class="note-btn">{{ auth()->user()->is_admin ? 'Report' : 'My report' }}</a>
      @if($today)
      @if($this->leadsTodTeam())
      <button type="button" class="announce-post-btn tasks-new" wire:click="openTeamTodForm">{{ $this->hasTeamTod() ? 'Change team TOD' : 'Fill team TOD' }}</button>
      @elseif(! $this->myTodLeads)
      <button type="button" class="announce-post-btn tasks-new" wire:click="openTodForm">{{ $mine ? 'Change my TOD' : 'Add my TOD' }}</button>
      @endif
      @endif
    </div>
  </div>

  <h3 class="note-title tod-day" wire:key="tod-day">{{ $today ? 'Today, ' : '' }}{{ $date->format($date->isCurrentYear() ? 'l, j F' : 'l, j F Y') }}</h3>
  @if($missing)<p class="note-meta tod-missing" wire:key="tod-missing">Not added yet: {{ implode(', ', $missing) }}</p>@endif

  @if($today && $this->myTodLeads)
  <p class="note-meta tod-missing" wire:key="tod-by-tl">{{ implode(' or ', $this->myTodLeads) }} (TL) {{ $this->leadsTodTeam() ? 'can add your TOD, or you add it yourself.' : 'adds your TOD.' }}</p>
  @if($mine && ! $this->leadsTodTeam() && $this->canRemoveTod($mine))
  <p class="tod-remind" role="status" wire:key="tod-remind">You added your own TOD today. Your TL adds it now, so please remove yours.</p>
  @endif
  @endif

  @if($tods)
  @foreach($this->todSheets as $number => $sheet)
  <div class="tod-card tod-sheet" wire:key="tod-sheet-{{ $number }}">
    @if($sheet['title'])<h3 class="tod-sheet-title">{{ $sheet['title'] }}</h3>@endif
    @foreach($sheet['tods'] as $tod)
    @php $many = count($tod->projects) > 1; @endphp
    <article class="tod-row" wire:key="tod-{{ $tod->id }}">
      <header class="tod-card-head">
        <div class="tod-who">
          <h3>{{ $tod->user->name }}{{ $tod->user_id === auth()->id() ? ' (You)' : '' }}</h3>
          @unless($many)<p class="tod-status"><b>Status:</b> @foreach(Tod::statuses($tod->projects[0] ?? []) as $way) <span class="tod-kind tod-kind--{{ $way }}">{{ Tod::KINDS[$way] }}</span>@endforeach</p>@endunless
        </div>
        @if($this->canRemoveTod($tod))
        <button type="button" class="tod-remove" wire:click="removeTod({{ $tod->user_id }})" wire:confirm="It is taken out of the TOD of today."
                data-confirm-title="Remove {{ $tod->user_id === auth()->id() ? 'your TOD' : 'the TOD of ' . $tod->user->name }}?" data-confirm-button="Remove" aria-label="Remove the TOD of {{ $tod->user->name }}">Remove</button>
        @endif
      </header>
      @foreach($tod->projects as $project)
      <dl class="tod-lines">
        @if($many)<div><dt>Status:</dt><dd>@foreach(Tod::statuses($project) as $way) <span class="tod-kind tod-kind--{{ $way }}">{{ Tod::KINDS[$way] }}</span>@endforeach</dd></div>@endif
        @foreach(Tod::lines($project) as [$label, $text])
        <div><dt>{{ $label }}:</dt><dd>{{ $text ?? '-' }}</dd></div>
        @endforeach
      </dl>
      @endforeach
    </article>
    @endforeach
    <footer class="tod-foot">
      @if($sheet['note'])<p class="tod-text tod-please"><b>Please note:</b> {{ $sheet['note'] }}</p>@endif
      <p class="tod-billing">Total online billing: <strong>{{ round(array_sum(array_map(fn ($tod) => $tod->hours('online'), $sheet['tods'])), 2) }} hours</strong></p>
    </footer>
  </div>
  @endforeach
  @else
  <div class="pending-empty" wire:key="tod-empty">
    <h3>No TOD {{ $today ? 'yet' : 'on this day' }}</h3>
    @if($today)<p>{{ $this->leadsTodTeam() ? 'Write the TOD of your team in one form. Everyone in the team sees it.' : ($this->myTodLeads ? 'It shows here when your TL adds it.' : 'Add what you work on today. Everyone in the team sees it.') }}</p>@endif
  </div>
  @endif
  @endif
</div>
