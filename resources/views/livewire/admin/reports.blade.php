<div class="adm">

    @foreach (['success', 'error'] as $kind)
        @if (session()->has($kind))
            <div class="flash-toast flash-toast--{{ $kind }}" role="alert">
                <span class="flash-toast-msg">{{ session($kind) }}</span>
                <button class="flash-toast-close" aria-label="Dismiss">✕</button>
            </div>
        @endif
    @endforeach

    <div class="adm-head">
        <div>
            <h1>Reports</h1>
            <p>Messages people reported. You see only the reported message, not the rest of the chat.</p>
        </div>
    </div>

    <div class="adm-tabs">
        <button type="button" wire:click="showTab('open')" class="adm-page" @if ($tab === 'open') aria-current="true" @endif>Waiting ({{ $waiting }})</button>
        <button type="button" wire:click="showTab('closed')" class="adm-page" @if ($tab === 'closed') aria-current="true" @endif>Closed</button>
    </div>

    <div class="adm-reports">
        @forelse ($cases as $key => $case)
            @php
                $report  = $case->first();
                $message = $report->message;
                $kinds   = ['image' => 'Photo', 'voice' => 'Voice message', 'file' => 'File', 'poll' => 'Poll'];
                $file    = $tab === 'open' && $message?->file_path ? route('reports.file', $report->id) : null;
            @endphp
            <article class="adm-card adm-panel adm-report" wire:key="case-{{ $key }}">
                <header>
                    <div class="adm-person">
                        @if ($report->sender) <x-admin.avatar :user="$report->sender" /> @endif
                        <span>{{ $report->sender_name }}
                            @if (! $report->sender) <small>(deleted user)</small>
                            @elseif ($report->sender->isSuspended()) <small>(suspended)</small> @endif
                        </span>
                    </div>
                    <span class="adm-count">Sent {{ $report->sent_at?->format('j M Y, g:i A') }}</span>
                </header>

                <blockquote>
                    @isset ($kinds[$report->message_type]) <small>{{ $kinds[$report->message_type] }}</small> @endisset
                    @if ($file && $report->message_type === 'image')
                        <a href="{{ $file }}" target="_blank" rel="noopener"><img src="{{ $file }}" alt="Reported photo" loading="lazy"></a>
                    @elseif ($file && $report->message_type === 'voice')
                        <audio controls preload="none" src="{{ $file }}"></audio>
                    @elseif ($file)
                        <a href="{{ $file }}" target="_blank" rel="noopener">{{ $message->fileName() }}</a>
                    @endif
                    @if ($report->message_text && ! ($file && $report->message_type === 'file')) <p>{{ $report->message_text }}</p> @endif
                </blockquote>
                @if ($tab === 'open' && (! $message || $message->trashed()))
                    <p class="adm-hint">It has been deleted from the chat since then.</p>
                @elseif ($tab === 'open' && $message->type === 'text' && $message->body !== $report->message_text)
                    <p class="adm-hint">The sender changed it after the report. This is the reported text.</p>
                @endif

                <ul>
                    @foreach ($case as $one)
                        <li><b>{{ $one->reasonLabel() }}</b>, reported by {{ $one->reporter?->name ?? 'a deleted user' }} {{ $one->created_at->diffForHumans() }}
                            @if ($one->note) <span>“{{ $one->note }}”</span> @endif</li>
                    @endforeach
                </ul>

                <footer>
                    @if ($tab === 'open')
                        <button type="button" class="adm-btn adm-btn--main" wire:click="decide({{ $report->id }})">Decide</button>
                    @else
                        <span class="adm-count">
                            {{ match (true) {
                                $report->message_deleted && $report->sender_suspended => 'Message deleted, sender suspended',
                                $report->message_deleted  => 'Message deleted',
                                $report->sender_suspended => 'Sender suspended',
                                default                   => 'No action',
                            } }}, by {{ $report->closedBy?->name ?? 'a deleted user' }} on {{ $report->closed_at->format('j M Y, g:i A') }}
                        </span>
                    @endif
                </footer>
            </article>
        @empty
            <div class="adm-card adm-none">{{ $tab === 'open' ? 'No reports are waiting.' : 'No report has been closed yet.' }}</div>
        @endforelse
    </div>

    @if ($deciding)
        @php $there = $deciding->message && ! $deciding->message->trashed(); $active = $deciding->sender && ! $deciding->sender->isSuspended(); @endphp
        <div class="adm-back" wire:click.self="cancel" wire:keydown.escape.window="cancel" role="dialog" aria-modal="true" aria-labelledby="decideTitle">
            <form class="adm-card adm-box" wire:submit="close">
                <div class="adm-box-head">
                    <div>
                        <h2 id="decideTitle">Close this report</h2>
                        <p>Tick what should happen. Tick nothing if the message is fine.</p>
                    </div>
                    <button type="button" class="adm-close" wire:click="cancel" aria-label="Close">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                </div>
                <div class="adm-reports">
                    <label class="adm-check">
                        <input type="checkbox" wire:model="deleteMessage" @disabled(! $there)>
                        <span><strong>Delete the message</strong><small>{{ $there ? 'For everyone in the chat. This cannot be undone.' : 'It is already deleted.' }}</small></span>
                    </label>
                    <label class="adm-check">
                        <input type="checkbox" wire:model="suspendSender" @disabled(! $active)>
                        <span><strong>Suspend {{ $deciding->sender_name }}</strong><small>{{ $active ? 'Logged out now, until you activate the account on the Users page.' : ($deciding->sender ? 'The account is already suspended.' : 'The account no longer exists.') }}</small></span>
                    </label>
                </div>
                <div class="adm-box-end">
                    <button type="button" class="adm-btn" wire:click="cancel">Cancel</button>
                    <button type="submit" class="adm-btn adm-btn--main" wire:loading.attr="disabled" wire:target="close">Close report</button>
                </div>
            </form>
        </div>
    @endif

</div>
