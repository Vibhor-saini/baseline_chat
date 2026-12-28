{{-- Photo, or the first letter on the person's colour. Needs $id, $name, $photo (a path or null) --}}
<span class="person-avatar" style="background:{{ \App\Helpers\AvatarColor::gradient($id) }}" aria-hidden="true">
  {{ mb_strtoupper(mb_substr($name, 0, 1)) }}
  @if($photo)<img src="{{ Storage::url($photo) }}" alt="" onerror="this.remove()">@endif
</span>
