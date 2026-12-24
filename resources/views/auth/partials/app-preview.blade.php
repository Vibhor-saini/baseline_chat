{{-- A still of the group chat for the sign-in page. Made-up people, real features. --}}
@php
    $chats = [
        ['W', 'Website launch', 'Ravi is typing…', '10:09', null, true, '#7b7dd6'],
        ['M', 'Meera Joshi', 'Sent you the final logo', '9:58', 2, false, '#b3527c'],
        ['R', 'Ravi Nair', 'You: See you at 4', '9:41', null, false, '#2f7f8f'],
        ['D', 'Design team', 'Asha: 3 photos', '9:20', 5, false, '#a8702a'],
        ['K', 'Kabir Shah', 'Voice message', 'Yesterday', null, false, '#4d7f3c'],
        ['A', 'Asha Verma', 'You: Thank you!', 'Yesterday', null, false, '#6d55b8'],
    ];
    $wave = [5, 9, 14, 8, 17, 12, 20, 10, 15, 7, 13, 19, 9, 16, 11, 6, 14, 18, 8, 12, 5, 10, 15, 7];
@endphp
<div class="pv" aria-hidden="true">
    <div class="pv-list">
        <div class="pv-list-title">Chat</div>
        <div class="pv-search">Search conversations…</div>
        @foreach ($chats as [$letter, $name, $line, $time, $unread, $open, $colour])
            <div class="pv-chat {{ $open ? 'is-open' : '' }}">
                <span class="pv-face" style="background:{{ $colour }}">{{ $letter }}</span>
                <span class="pv-chat-text"><b>{{ $name }}</b><small>{{ $line }}</small></span>
                <span class="pv-chat-side"><time>{{ $time }}</time>@if ($unread)<i>{{ $unread }}</i>@endif</span>
            </div>
        @endforeach
    </div>

    <div class="pv-main">
        <div class="pv-head">
            <span class="pv-face" style="background:#7b7dd6">W</span>
            <span class="pv-chat-text"><b>Website launch</b><small>Asha, Kabir, Meera, Ravi and 2 more</small></span>
        </div>

        <div class="pv-messages">
            <div class="pv-msg" style="--n:0">
                <span class="pv-face" style="background:#b3527c">M</span>
                <div class="pv-bubble"><em>Meera</em>Homepage text is approved. <mark>@Kabir</mark> can you change the banner?<time>10:02</time></div>
            </div>

            <div class="pv-msg" style="--n:1">
                <span class="pv-face" style="background:#4d7f3c">K</span>
                <div class="pv-bubble pv-voice">
                    <svg width="30" height="30" viewBox="0 0 30 30"><circle cx="15" cy="15" r="15" fill="#6264a7"/><path d="M12 9.5v11l9-5.5z" fill="#fff"/></svg>
                    <span class="pv-wave">@foreach ($wave as $i => $height)<i class="{{ $i < 9 ? 'is-heard' : '' }}" style="height:{{ $height }}px"></i>@endforeach</span>
                    <time>0:18</time>
                </div>
            </div>

            <div class="pv-msg is-mine" style="--n:2">
                <div class="pv-bubble">New banner is up. Please check it once.<time>10:06
                    <svg width="16" height="10" viewBox="0 0 16 10" fill="none" stroke="#7fdcff" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M1 5.5 4 8.5 10 1.5M7.5 8 8 8.5 14.5 1.5"/></svg></time>
                    <span class="pv-react">👍 4</span>
                </div>
            </div>

            <div class="pv-msg" style="--n:3">
                <span class="pv-face" style="background:#b3527c">M</span>
                <div class="pv-bubble pv-poll">
                    <em>Meera</em><b>When do we go live?</b>
                    <div class="pv-option"><span>Thursday evening</span><span>4</span><u style="--w:67%"></u></div>
                    <div class="pv-option"><span>Friday morning</span><span>2</span><u style="--w:33%"></u></div>
                </div>
            </div>

            <div class="pv-typing" style="--n:5">Ravi is typing<i></i><i></i><i></i></div>
        </div>

        <div class="pv-compose">Type a message…
            <svg width="34" height="34" viewBox="0 0 34 34"><rect width="34" height="34" rx="7" fill="#6264a7"/><path d="m25 9-6 16-3.2-6.8L9 15z" fill="none" stroke="#fff" stroke-width="1.8" stroke-linejoin="round"/></svg>
        </div>
    </div>
</div>
