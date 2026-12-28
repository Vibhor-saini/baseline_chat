{{-- The frame of every sign-in page: the form on the left, the app on the right --}}
@props(['title', 'animate' => false])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} — {{ config('app.name', 'Baseline Chat') }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    {{-- Colours and fonts come from chat.css, so this page matches the app --}}
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            min-height: calc(100vh / var(--zoom));
            background: var(--bg-base);
            color: var(--text-primary);
            font-family: 'DM Sans', 'Segoe UI', system-ui, sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        .si { display: grid; grid-template-columns: minmax(420px, 38fr) 62fr; min-height: calc(100vh / var(--zoom)); }

        /* ── Form side ── */
        .si-form {
            display: flex;
            flex-direction: column;
            padding: 36px clamp(24px, 4.5vw, 72px);
        }

        .si-brand, .si-foot { width: 100%; max-width: 400px; margin: 0 auto; }
        .si-brand { display: flex; align-items: center; gap: 12px; font: 700 1.05rem 'Space Grotesk', sans-serif; }
        .si-brand span {
            display: grid; place-items: center;
            width: 38px; height: 38px;
            border-radius: 10px;
            background: var(--accent); color: #fff;
            font-size: 1.15rem;
        }

        .si-box { width: 100%; max-width: 400px; margin: auto; padding: 40px 0; }
        .si-box h1 { font: 700 2.15rem/1.15 'Space Grotesk', sans-serif; letter-spacing: -.025em; }
        .si-lead { margin: 10px 0 32px; color: var(--text-secondary); line-height: 1.5; }

        .si-note {
            margin-bottom: 22px; padding: 12px 14px;
            border-radius: 8px;
            background: rgba(146,195,83,.13); color: var(--online);
            font-size: .9rem; line-height: 1.45;
        }

        .si-field { margin-bottom: 20px; }
        .si-field label { display: block; margin-bottom: 8px; font-size: .9rem; font-weight: 600; }

        .si-input { position: relative; }
        .si-input input {
            width: 100%; height: 50px;
            padding: 0 14px;
            border: 1px solid var(--border-dim); border-radius: 8px;
            background: var(--bg-deepest); color: var(--text-primary);
            font: inherit; font-size: 1rem;
            transition: border-color .15s, box-shadow .15s;
        }
        .si-input input:hover { border-color: rgba(255,255,255,.34); }
        .si-input input:focus { outline: none; border-color: var(--accent-bright); box-shadow: 0 0 0 3px var(--accent-glow); }
        .si-input input::placeholder { color: var(--text-muted); }
        .si-input input[aria-invalid="true"] { border-color: var(--danger); }
        /* Browsers paint a saved password light blue */
        .si-input input:-webkit-autofill {
            -webkit-text-fill-color: var(--text-primary);
            box-shadow: inset 0 0 0 50px var(--bg-deepest);
        }
        .si-input input:-webkit-autofill:focus { box-shadow: inset 0 0 0 50px var(--bg-deepest), 0 0 0 3px var(--accent-glow); }
        .si-input input.has-eye { padding-right: 52px; }

        .si-eye {
            position: absolute; top: 3px; right: 3px;
            display: grid; place-items: center;
            width: 44px; height: 44px;
            border: 0; border-radius: 6px;
            background: none; color: var(--text-secondary);
            cursor: pointer;
        }
        .si-eye:hover { color: var(--text-primary); }

        .si-error { margin-top: 8px; color: var(--danger); font-size: .88rem; line-height: 1.45; }

        .si-strength { height: 4px; margin-top: 10px; overflow: hidden; border-radius: 2px; background: var(--border-dim); }
        .si-strength div { width: 0; height: 100%; transition: width .3s, background .3s; }
        .si-strength-word { min-height: 1.3em; margin-top: 5px; color: var(--text-secondary); font-size: .82rem; }

        .si-code { font-size: 1.35rem !important; letter-spacing: .14em; }
        .si-box strong { color: var(--text-primary); font-weight: 600; overflow-wrap: anywhere; }

        .si-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 4px 0 26px; font-size: .92rem; }
        .si-row label { display: flex; align-items: center; gap: 9px; min-height: 32px; color: var(--text-secondary); cursor: pointer; }
        .si-row input { width: 18px; height: 18px; border: 1px solid var(--text-muted); border-radius: 4px; background-color: var(--bg-deepest); color: var(--accent); cursor: pointer; }
        .si-row input:checked { border-color: var(--accent); background-color: var(--accent); }

        .si a { color: #a3a5ea; text-decoration: none; }
        .si a:hover { text-decoration: underline; }

        .si-submit {
            width: 100%; height: 50px;
            border: 0; border-radius: 8px;
            background: var(--accent); color: #fff;
            font: 600 1rem 'DM Sans', sans-serif;
            cursor: pointer;
            transition: background .15s;
        }
        .si-submit:hover  { background: #7072b8; }
        .si-submit:active { background: #55579a; }

        .si a:focus-visible, .si button:focus-visible, .si-row input:focus-visible {
            outline: 2px solid #a3a5ea; outline-offset: 3px; border-radius: 4px;
        }

        .si-help { margin-top: 26px; color: var(--text-secondary); font-size: .92rem; line-height: 1.55; }
        .si-foot { color: var(--text-muted); font-size: .82rem; }

        /* ── App side ── */
        .si-stage {
            display: flex;
            flex-direction: column;
            gap: clamp(28px, 4.5vh, 52px);
            height: calc(100vh / var(--zoom));
            position: sticky; top: 0;
            padding: clamp(36px, 7vh, 76px) clamp(32px, 4.5vw, 76px) 0;
            overflow: hidden;
            background: #45478a;
        }
        .si-stage h2 {
            max-width: 15ch;
            color: #fff;
            font: 700 clamp(2.1rem, 3.7vw, 3.5rem)/1.06 'Space Grotesk', sans-serif;
            letter-spacing: -.035em;
            text-wrap: balance;
        }
        .si-stage p { max-width: 46ch; margin-top: 16px; color: #dcddf5; font-size: 1.06rem; line-height: 1.55; }

        /* ── The picture of the app ── */
        .pv {
            flex: 1; min-height: 0;
            display: grid; grid-template-columns: 236px 1fr;
            max-width: 940px; width: 100%;
            overflow: hidden;
            border-radius: 14px 14px 0 0;
            background: #1f1f1f;
            box-shadow: 0 -2px 60px rgba(16,16,48,.45);
            font-size: .86rem;
            user-select: none;
        }
        .pv-face {
            flex: none; display: grid; place-items: center;
            width: 34px; height: 34px;
            border-radius: 50%;
            color: #fff; font-weight: 700; font-size: .82rem;
        }
        .pv time { color: #a2a2ac; font-size: .7rem; white-space: nowrap; }

        .pv-list { padding: 18px 10px; background: #252526; border-right: 1px solid #38383c; overflow: hidden; }
        .pv-list-title { padding: 0 8px; font: 700 1.02rem 'Space Grotesk', sans-serif; }
        .pv-search { margin: 14px 6px 12px; padding: 9px 12px; border-radius: 7px; background: #1f1f1f; color: #96969f; font-size: .8rem; }
        .pv-chat { display: flex; align-items: center; gap: 10px; padding: 10px 8px; border-radius: 8px; }
        .pv-chat.is-open { background: #3b3c5c; }
        .pv-chat-text { min-width: 0; flex: 1; }
        .pv-chat-text b, .pv-chat-text small { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pv-chat-text b { font-weight: 600; }
        .pv-chat-text small { margin-top: 2px; color: #b4b4bd; font-size: .76rem; }
        .pv-chat-side { display: flex; flex-direction: column; align-items: flex-end; gap: 4px; }
        .pv-chat-side i { min-width: 18px; padding: 1px 5px; border-radius: 9px; background: #6264a7; color: #fff; font: 700 .68rem/16px 'DM Sans', sans-serif; text-align: center; }

        .pv-main { display: flex; flex-direction: column; min-width: 0; min-height: 0; }
        .pv-head { display: flex; align-items: center; gap: 11px; padding: 13px 20px; border-bottom: 1px solid #38383c; background: #252526; }
        .pv-messages { flex: 1; min-height: 0; display: flex; flex-direction: column; justify-content: flex-end; gap: 13px; padding: 16px 20px 10px; overflow: hidden; }
        .pv-msg { display: flex; align-items: flex-end; gap: 9px; }
        .pv-msg.is-mine { justify-content: flex-end; margin-bottom: 11px; }
        .pv-bubble { position: relative; max-width: 74%; padding: 10px 13px; border-radius: 12px 12px 12px 3px; background: #3e3e42; line-height: 1.45; }
        .pv-bubble em { display: block; margin-bottom: 2px; color: #b9bbf5; font-style: normal; font-weight: 600; font-size: .76rem; }
        .pv-bubble mark { background: none; color: #7fdcff; font-weight: 600; }
        .pv-bubble > time { margin-left: 10px; }
        .is-mine .pv-bubble { border-radius: 12px 12px 3px 12px; background: #6264a7; }
        .is-mine time { color: #e3e4fa; }
        .is-mine time svg { display: inline; margin-left: 3px; vertical-align: -1px; }
        .pv-react { position: absolute; right: 10px; bottom: -15px; padding: 2px 8px; border-radius: 11px; background: #2d2d30; border: 1px solid #4a4a50; font-size: .72rem; }
        .pv-voice { display: flex; align-items: center; gap: 11px; }
        .pv-wave { display: flex; align-items: center; gap: 2px; height: 22px; }
        .pv-wave i { width: 3px; border-radius: 2px; background: #7d7d86; }
        .pv-wave i.is-heard { background: #a3a5ea; }
        .pv-poll { width: 300px; }
        .pv-poll > b { display: block; margin-bottom: 9px; font-weight: 600; font-size: .92rem; }
        .pv-option { display: flex; flex-wrap: wrap; justify-content: space-between; margin-top: 8px; }
        .pv-option u { flex: 0 0 100%; height: 6px; margin-top: 5px; border-radius: 3px; background: linear-gradient(#8f91e0, #8f91e0) no-repeat 0 / var(--w) 100% #56565c; }
        .pv-typing { display: flex; align-items: center; gap: 4px; min-height: 18px; color: #b4b4bd; font-size: .78rem; }
        .pv-typing i { width: 4px; height: 4px; border-radius: 50%; background: #b4b4bd; }
        .pv-typing i:first-of-type { margin-left: 4px; }
        .pv-compose { display: flex; align-items: center; justify-content: space-between; margin: 4px 20px 20px; padding: 7px 7px 7px 15px; border: 1px solid #46464a; border-radius: 10px; background: #2d2d30; color: #a2a2ac; }

        /* The chat fills in once, then stays still. Not again after a failed sign-in. */
        @if ($animate && $errors->isEmpty())
        @media (prefers-reduced-motion: no-preference) {
            .pv-msg, .pv-typing { animation: pvIn .45s cubic-bezier(.2,.8,.3,1) calc(.35s + var(--n) * .38s) both; }
            .pv-option u { animation: pvVote .7s cubic-bezier(.2,.8,.3,1) 1.75s both; }
            .pv-typing i { animation: pvDot 1.2s ease-in-out 2.4s 4; }
            .pv-typing i:nth-of-type(2) { animation-delay: 2.55s; }
            .pv-typing i:nth-of-type(3) { animation-delay: 2.7s; }
        }
        @endif
        @keyframes pvIn   { from { opacity: 0; transform: translateY(14px); } }
        @keyframes pvVote { from { background-size: 0 100%; } }
        @keyframes pvDot  { 50% { transform: translateY(-3px); } }

        @media (max-width: 1240px) {
            .pv { grid-template-columns: 1fr; }
            .pv-list { display: none; }
        }
        @media (max-width: 920px) {
            .si { grid-template-columns: 1fr; }
            .si-stage { display: none; }
            .si-form { padding: 24px; }
        }
        @media (max-height: 700px) { .si-stage p { display: none; } }
    </style>
</head>
<body>

<div class="si">

    <main class="si-form">
        <div class="si-brand"><span>B</span>Baseline Chat</div>

        <div class="si-box">
            {{ $slot }}
        </div>

        <p class="si-foot">© {{ date('Y') }} Baseline IT Development</p>
    </main>

    <aside class="si-stage">
        <div>
            <h2>Talk it over. Get it done.</h2>
            <p>Chats, groups, files, voice messages and polls for everyone at Baseline IT Development.</p>
        </div>
        @include('auth.partials.app-preview')
    </aside>

</div>

<script>
    document.querySelectorAll('.si-eye').forEach(button => button.addEventListener('click', () => {
        const input = document.getElementById(button.dataset.for);
        const show  = input.type === 'password';
        input.type = show ? 'text' : 'password';
        button.querySelector('line').style.display = show ? '' : 'none';
        button.setAttribute('aria-pressed', show);
        button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    }));
</script>

</body>
</html>
