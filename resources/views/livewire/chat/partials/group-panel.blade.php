{{-- Group info: any member can edit it and add people; admins can also remove people --}}
@php
  $group   = $selectedConversation;
  $members = $this->groupMembers;
  $isAdmin = $this->amGroupAdmin();
  $isTeam  = $group->is_team;                  // only the app's admins choose who is in a team
  $word    = $isTeam ? 'team' : 'group';
  $title   = ['view' => ucfirst($word) . ' info', 'edit' => 'Edit ' . $word, 'add' => 'Add people', 'activity' => ucfirst($word) . ' activity'][$groupPanel] ?? 'Group info';
@endphp
<div class="modal-backdrop" role="dialog" aria-modal="true" aria-label="{{ $title }}" id="groupPanel"
     @if($groupPanel === 'view') wire:click.self="closeGroupPanel" @endif
     x-data x-on:keydown.escape.window="if (! document.querySelector('.app-dialog')) $wire.{{ $groupPanel === 'view' ? 'closeGroupPanel()' : 'openGroupPanel()' }}">
  <div class="fwd-modal-box group-modal" wire:key="group-panel-{{ $groupPanel }}">
    <div class="fwd-modal-header">
      <h3 class="fwd-modal-title">{{ $title }}</h3>
      <button type="button" class="modal-close" wire:click="closeGroupPanel" aria-label="Close">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
      </button>
    </div>

    @if($groupPanel === 'edit')
    <form wire:submit="saveGroupInfo" class="group-form">
      @php $showsOld = ! $groupPhoto && ! $groupPhotoRemoved && $group->chatPhotoUrl(); @endphp
      <div class="fwd-modal-section group-modal-top">
        <label class="group-photo-pick" title="Change photo">
          <input type="file" wire:model="groupPhoto" accept="image/jpeg,image/png,image/webp,image/gif" aria-label="Group photo">
          @if($groupPhoto && $groupPhoto->isPreviewable())
            <img src="{{ $groupPhoto->temporaryUrl() }}" alt="">
          @elseif($showsOld)
            <img src="{{ $group->chatPhotoUrl() }}" alt="">
          @else
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
          @endif
          <span class="group-photo-busy" wire:loading.flex wire:target="groupPhoto">…</span>
        </label>
        <div class="group-name-wrap">
          <label class="fwd-modal-label" for="groupEditName">{{ ucfirst($word) }} name <span class="fwd-modal-required" aria-hidden="true">*</span></label>
          <input type="text" id="groupEditName" wire:model="groupName" maxlength="60" autocomplete="off" class="group-name-input">
        </div>
      </div>
      @if($groupPhoto || $showsOld)
        <button type="button" class="group-photo-remove" wire:click="removeGroupPhoto">Remove photo</button>
      @endif
      @error('groupPhoto') <p class="group-error" role="alert">{{ $message }}</p> @enderror
      @error('groupName')  <p class="group-error" role="alert">{{ $message }}</p> @enderror

      <div class="fwd-modal-section">
        <label class="fwd-modal-label" for="groupEditDescription">Description</label>
        <textarea id="groupEditDescription" wire:model="groupDescription" maxlength="500" rows="4"
                  class="group-name-input group-description-input" placeholder="What is this {{ $word }} for? (optional)"></textarea>
      </div>
      @error('groupDescription') <p class="group-error" role="alert">{{ $message }}</p> @enderror

      <div class="fwd-modal-footer">
        <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="openGroupPanel">Cancel</button>
        <button type="submit" class="fwd-modal-btn fwd-modal-btn--forward fwd-modal-btn--active"
                wire:loading.attr="disabled" wire:target="saveGroupInfo, groupPhoto">Save</button>
      </div>
    </form>

    @elseif($groupPanel === 'add')
    <form wire:submit="addGroupPeople" class="group-form">
      @include('livewire.chat.partials.group-people', ['contacts' => $this->groupAddable, 'emptyText' => 'Everyone you chat with is already in this group.'])
      @error('groupPeople') <p class="group-error" role="alert">{{ $message }}</p> @enderror
      <p class="group-note">New people will also see all the old messages, photos and files of this group.</p>

      <div class="fwd-modal-footer">
        <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="openGroupPanel">Cancel</button>
        <button type="submit" class="fwd-modal-btn fwd-modal-btn--forward fwd-modal-btn--active"
                wire:loading.attr="disabled" wire:target="addGroupPeople" @disabled(! $groupPeople)>Add to group</button>
      </div>
    </form>

    @elseif($groupPanel === 'activity')
    <div class="fwd-modal-section">
      <ul class="fwd-modal-list group-activity">
        @forelse($this->groupActivity as $line)
          <li wire:key="group-activity-{{ $line['id'] }}"><span>{{ $line['text'] }}</span><time>{{ $line['time'] }}</time></li>
        @empty
          <li class="fwd-modal-empty">Changes to the {{ $word }} will show here, with who made them.</li>
        @endforelse
      </ul>
    </div>
    <div class="fwd-modal-footer">
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="openGroupPanel">Back</button>
    </div>

    @else
    <div class="group-card">
      <div class="group-card-photo">
        @if($group->chatPhotoUrl())
          <img src="{{ $group->chatPhotoUrl() }}" alt="">
        @else
          <span style="background:{{ $group->chatColor() }}">{{ $group->chatInitial() }}</span>
        @endif
      </div>
      <div class="group-card-name">{{ $group->name }}</div>
      <div class="group-card-made">Created {{ $group->creator ? 'by ' . $group->creator->name . ' ' : '' }}on {{ $group->created_at->format('j M Y') }}</div>
      @if($group->description)
        <p class="group-card-description">{{ $group->description }}</p>
      @endif
      <div class="group-card-actions">
        @if(! $isTeam || $isAdmin)
        <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="openGroupPanel('edit')">Edit {{ $word }}</button>
        @endif
        @unless($isTeam)
        <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="openGroupPanel('add')"
                @disabled(count($members) >= \App\Models\Conversation::GROUP_MAX_MEMBERS)>Add people</button>
        @endunless
        <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel" wire:click="openGroupPanel('activity')">Activity</button>
      </div>
    </div>

    @if($this->joinRequests || $errors->has('joinRequests'))
    <div class="fwd-modal-section">
      <div class="fwd-modal-label">Wants to join ({{ count($this->joinRequests) }})</div>
      @error('joinRequests') <p class="group-error group-error--inside" role="alert">{{ $message }}</p> @enderror
      <ul class="fwd-modal-list group-member-list join-requests">
        @foreach($this->joinRequests as $person)
        <li class="group-member" wire:key="join-request-{{ $person['id'] }}">
          <div class="group-member-row">
            <span class="fwd-modal-conv-avatar" style="background:{{ $person['color'] }}">
              @if($person['photo'])<img src="{{ $person['photo'] }}" alt="" class="fwd-modal-conv-avatar-img">@else{{ mb_strtoupper(mb_substr($person['name'], 0, 1)) }}@endif
            </span>
            <span class="fwd-modal-conv-name">{{ $person['name'] }}<small>{{ $person['email'] ? $person['email'] . ' · ' : '' }}Asked {{ $person['time'] }}</small></span>
          </div>
          <div class="group-member-actions">
            <button type="button" class="join-approve" wire:click="approveJoinRequest({{ $person['id'] }})" wire:loading.attr="disabled" aria-label="Approve {{ $person['name'] }}">Approve</button>
            <button type="button" class="group-danger" wire:click="declineJoinRequest({{ $person['id'] }})" wire:loading.attr="disabled" aria-label="Decline {{ $person['name'] }}">Decline</button>
          </div>
        </li>
        @endforeach
      </ul>
      <p class="group-note group-note--inside">If you approve, they also see the old messages, photos and files.</p>
    </div>
    @endif

    @if($isAdmin)
    <div class="fwd-modal-section group-settings">
      <div class="fwd-modal-label">Admin settings</div>
      <label class="group-setting" wire:key="admins-only-{{ $group->admins_only ? 1 : 0 }}">
        <span>Only admins can send messages<small>Everyone else can read, react and vote.</small></span>
        <input type="checkbox" class="group-check" @checked($group->admins_only)
               wire:click="setAdminsOnly({{ $group->admins_only ? 'false' : 'true' }})">
      </label>
      @unless($isTeam)
      <div class="group-setting group-invite">
        <span>Invite link<small>{{ $group->invite_code ? ($group->join_approval ? 'Anyone with an account who has this link can ask to join.' : 'Anyone with an account who has this link can join.') : 'People can join by opening a link.' }}</small></span>
        @if($group->invite_code)
        <input type="text" readonly class="group-name-input" value="{{ $group->inviteUrl() }}" aria-label="Invite link" onclick="this.select()">
        <div class="group-member-actions">
          <button type="button" onclick="window._copyMessageText(@js($group->inviteUrl()))">Copy link</button>
          <button type="button" wire:click="newInviteLink"
                  wire:confirm="The old link will stop working." data-confirm-title="Make a new link?" data-confirm-button="New link">New link</button>
          <button type="button" class="group-danger" wire:click="turnOffInviteLink"
                  wire:confirm="Nobody will be able to join with it any more." data-confirm-title="Turn off the invite link?" data-confirm-button="Turn off">Turn off</button>
        </div>
        @else
        <div class="group-member-actions"><button type="button" wire:click="newInviteLink">Turn on</button></div>
        @endif
      </div>
      <label class="group-setting" wire:key="join-approval-{{ $group->join_approval ? 1 : 0 }}">
        <span>Admins approve people who use the link<small>People added by a member join at once.</small></span>
        <input type="checkbox" class="group-check" @checked($group->join_approval)
               wire:click="setJoinApproval({{ $group->join_approval ? 'false' : 'true' }})">
      </label>
      @endunless
    </div>
    @endif

    <div class="fwd-modal-section">
      <div class="fwd-modal-label">{{ count($members) }} {{ count($members) === 1 ? 'member' : 'members' }}</div>
      <ul class="fwd-modal-list group-member-list">
        @foreach($members as $member)
          @php $isMe = $member->id === auth()->id(); $memberIsAdmin = $member->pivot->role === 'admin'; @endphp
          <li class="group-member" wire:key="group-member-{{ $member->id }}" x-data="{ open: false }">
            <div class="group-member-row">
              <span class="fwd-modal-conv-avatar" style="background:{{ \App\Helpers\AvatarColor::gradient($member->id) }}">
                @if($member->profile_image)
                  <img src="{{ Storage::url($member->profile_image) }}" alt="" class="fwd-modal-conv-avatar-img">
                @else
                  {{ mb_strtoupper(mb_substr($member->name, 0, 1)) }}
                @endif
              </span>
              <span class="fwd-modal-conv-name">{{ $member->name }}{{ $isMe ? ' (You)' : '' }}@if($member->work())<small>{{ $member->work() }}</small>@endif</span>
              @if($memberIsAdmin)<span class="group-admin-badge">Admin</span>@endif
              @if($isAdmin && ! $isMe && ! $isTeam)
              <button type="button" class="group-member-more" x-on:click="open = ! open" x-bind:aria-expanded="open"
                      aria-label="Options for {{ $member->name }}" title="Options">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg>
              </button>
              @endif
            </div>
            @if($isAdmin && ! $isMe && ! $isTeam)
            <div class="group-member-actions" x-show="open" style="display:none">
              <button type="button" wire:click="setGroupAdmin({{ $member->id }}, {{ $memberIsAdmin ? 'false' : 'true' }})" x-on:click="open = false">
                {{ $memberIsAdmin ? 'Remove as admin' : 'Make admin' }}
              </button>
              <button type="button" class="group-danger"
                      wire:click="removeGroupMember({{ $member->id }})"
                      wire:confirm="They will no longer see this group or its messages.{{ $group->invite_code ? ' The invite link will change too, so they can\'t come back with the old one.' : '' }}"
                      data-confirm-title="Remove {{ $member->name }}?" data-confirm-button="Remove">
                Remove from group
              </button>
            </div>
            @endif
          </li>
        @endforeach
      </ul>
    </div>

    @if($isTeam)
    <p class="group-note">
      @if(auth()->user()->is_admin)
        Add or remove people on the <a href="{{ route('teams.manage') }}" wire:navigate>Manage teams</a> page.
      @else
        Only the admins of the app choose who is in a team.
      @endif
    </p>
    @else
    <div class="fwd-modal-footer group-leave-footer">
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel group-danger"
              wire:click="leaveGroup"
              wire:confirm="You will no longer see this group or its messages. Anyone in the group can add you again."
              data-confirm-title="Leave {{ $group->name }}?" data-confirm-button="Leave">Leave group</button>
      @if($isAdmin)
      <button type="button" class="fwd-modal-btn fwd-modal-btn--cancel group-danger"
              wire:click="deleteGroup" wire:loading.attr="disabled"
              wire:confirm="Everyone in it loses this group and its messages, files, tasks and notes. This cannot be undone in the app."
              data-confirm-title="Delete {{ $group->name }}?" data-confirm-button="Delete group">Delete group</button>
      @endif
    </div>
    @endif
    @endif
  </div>
</div>
