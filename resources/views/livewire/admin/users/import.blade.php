<div class="adm">

    <div class="adm-head">
        <div>
            <h1>Import users</h1>
            <p>Add many people at once from a CSV file.</p>
        </div>
        <a href="{{ route('users.index') }}" wire:navigate class="adm-btn">Back to users</a>
    </div>

    <div class="adm-import">

        @if ($created)
            {{-- 3. Done --}}
            <div class="adm-card adm-notice" role="status">
                <strong>{{ count($created) }} {{ Str::plural('person', count($created)) }} added.</strong>
                Download the passwords now and give each person their own. They are not shown again after you leave this page.
            </div>
            <div class="adm-btn-row" style="margin-top: 0">
                <button type="button" class="adm-btn adm-btn--main" wire:click="downloadPasswords">Download passwords</button>
                <button type="button" class="adm-btn" wire:click="startAgain"
                        wire:confirm="Import another file? The passwords on this page will no longer be shown.">Import another file</button>
            </div>
            <div class="adm-card adm-list">
                <table class="adm-table adm-table--import">
                    <thead><tr><th>Name</th><th>Email</th><th>Password</th></tr></thead>
                    <tbody>
                        @foreach ($created as $person)
                            <tr wire:key="new-{{ $loop->index }}">
                                <td><strong>{{ $person['name'] }}</strong></td>
                                <td class="adm-soft adm-email">{{ $person['email'] }}</td>
                                <td class="adm-password">{{ $person['password'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @elseif ($list && ! $list['error'])
            {{-- 2. Check --}}
            @php $skipped = count($list['rows']) - $ready; @endphp
            <div class="adm-card adm-panel">
                <h2>Check the list</h2>
                <p>
                    <strong style="color: var(--text-1)">{{ $ready }} ready to add{{ $skipped ? ", {$skipped} will be skipped" : '' }}.</strong>
                    Nobody has been added yet. Each person gets their own password, which you see in the next step.
                </p>
                @if ($list['ignored'])
                    <p>Columns that are not used: {{ implode(', ', $list['ignored']) }}.</p>
                @endif
                @error('file') <p class="adm-error" role="alert">{{ $message }}</p> @enderror
                <div class="adm-btn-row">
                    @if ($ready)
                        <button type="button" class="adm-btn adm-btn--main" wire:click="import" wire:loading.attr="disabled" wire:target="import">
                            <span wire:loading.remove wire:target="import">Add {{ $ready }} {{ Str::plural('user', $ready) }}</span>
                            <span wire:loading wire:target="import">Adding…</span>
                        </button>
                    @endif
                    <button type="button" class="adm-btn" wire:click="startAgain" wire:loading.attr="disabled" wire:target="import">Choose another file</button>
                </div>
            </div>
            <div class="adm-card adm-list">
                <table class="adm-table adm-table--import">
                    <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Result</th></tr></thead>
                    <tbody>
                        @foreach ($list['rows'] as $row)
                            <tr wire:key="line-{{ $row['line'] }}">
                                <td>
                                    <strong>{{ $row['name'] ?: '(no name)' }}</strong>
                                    <span class="adm-line">Line {{ $row['line'] }}{{ implode('', array_map(fn ($text) => ' · ' . $text, array_filter([$row['job_title'], $row['department']]))) }}</span>
                                </td>
                                <td class="adm-soft adm-email">{{ $row['email'] ?: '(no email)' }}</td>
                                <td><span @class(['adm-tag', 'adm-tag--admin' => $row['is_admin'] || $row['is_tl'], 'adm-soft' => ! $row['is_admin'] && ! $row['is_tl']])>{{ $row['is_admin'] ? 'Admin' : ($row['is_tl'] ? "TL-{$row['tl_level']}" : 'Member') }}</span></td>
                                <td>
                                    @if ($row['problem'])
                                        <span class="adm-tag adm-tag--off" style="white-space: normal"><i></i>Skipped: {{ $row['problem'] }}</span>
                                    @else
                                        <span class="adm-tag"><i></i>Ready</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            {{-- 1. Choose --}}
            <div class="adm-card adm-panel">
                <h2>Choose the file</h2>
                <p>You will see every person first. Nobody is added until you confirm.</p>
                @if ($list) <p class="adm-error" role="alert">{{ $list['error'] }}</p> @endif
                @error('file') <p class="adm-error" role="alert">{{ $message }}</p> @enderror
                <div class="adm-btn-row">
                    <label class="adm-btn adm-btn--main adm-pick">
                        <span wire:loading.remove wire:target="file">Choose CSV file</span>
                        <span wire:loading wire:target="file">Checking…</span>
                        <input type="file" wire:model="file" accept=".csv,.txt,text/csv" aria-label="Choose CSV file">
                    </label>
                    <button type="button" class="adm-btn" wire:click="downloadSample">Download sample file</button>
                </div>
            </div>

            <div class="adm-card adm-panel">
                <h2>How the file should look</h2>
                <pre class="adm-sample">name,email,role,job title,department
Asha Verma,asha@example.com,member,Developer,Development
Ravi Nair,ravi@example.com,admin,HR Manager,HR</pre>
                <ul>
                    <li>The first line holds the column names. <code>name</code> and <code>email</code> are needed, in any order.</li>
                    <li><code>role</code> is <code>admin</code>, <code>tl-1</code>, <code>tl-2</code>, <code>tl-3</code> or <code>member</code>. Leave it out or empty for a member.</li>
                    <li><code>job title</code> and <code>department</code> can be left out or empty.</li>
                    <li>Other columns, such as phone, are not used.</li>
                    <li>Do not put passwords in the file. The app makes one for each person.</li>
                    <li>Up to {{ \App\Services\UserCsv::MAX_PEOPLE }} people in one file.</li>
                    <li>In Excel or Google Sheets, make the list and save or download it as CSV.</li>
                </ul>
            </div>
        @endif

    </div>
</div>
