{{-- What the message a thread belongs to says, in short. Needs $root --}}
@if($root->deleted_at) <em>This message was deleted</em>
@elseif($root->type === 'image') 📷 Photo{{ $root->body ? ': ' . $root->body : '' }}
@elseif($root->type === 'voice') 🎤 Voice message ({{ $root->durationLabel() }})
@elseif($root->type === 'file') 📎 {{ $root->fileName() }}{{ $root->body ? ': ' . $root->body : '' }}
@elseif($root->type === 'poll') 📊 {{ $root->body }}
@elseif(! $root->body && $root->forwarded_from_id) Forwarded message
@else {{ $root->body }}
@endif
