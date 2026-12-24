@props(['user'])
@if ($user->profile_image)
    <img src="{{ Storage::url($user->profile_image) }}" alt="" class="adm-avatar"
         onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
@endif
<span class="adm-avatar" aria-hidden="true"
      style="background: {{ \App\Helpers\AvatarColor::gradient($user->id) }};{{ $user->profile_image ? ' display: none;' : '' }}">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
