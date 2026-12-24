<x-auth-page title="Reset Password">
    <h1>Set a new password</h1>
    <p class="si-lead">Choose something strong that you haven't used before.</p>

    <form method="POST" action="{{ route('password.store') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        <div class="si-field">
            <label for="email">Email address</label>
            <div class="si-input">
                <input id="email" type="email" name="email" value="{{ old('email', $request->email) }}"
                       placeholder="you@baseline-it.com" required autofocus autocomplete="username"
                       @error('email') aria-invalid="true" aria-describedby="emailError" @enderror>
            </div>
            @error('email') <p class="si-error" id="emailError" role="alert">{{ $message }}</p> @enderror
        </div>

        <x-auth-password name="password" label="New password" required autocomplete="new-password" oninput="checkStrength(this.value)">
            <div class="si-strength"><div id="strength-fill"></div></div>
            <p class="si-strength-word" id="strength-label" aria-live="polite"></p>
            <p class="si-error" id="same-pass-error" role="alert" hidden>New password cannot be the same as your current password.</p>
        </x-auth-password>

        <x-auth-password name="password_confirmation" label="Confirm new password" required autocomplete="new-password" oninput="checkConfirm()">
            <p class="si-error" id="confirm-error" role="alert" hidden>Passwords do not match.</p>
        </x-auth-password>

        <button type="submit" class="si-submit">Reset password</button>
    </form>

    <p class="si-help"><a href="{{ route('login') }}">Back to sign in</a></p>

    <script>
        function checkConfirm() {
            const pw   = document.getElementById('password').value;
            const conf = document.getElementById('password_confirmation').value;
            const err  = document.getElementById('confirm-error');
            const confInput = document.getElementById('password_confirmation');
            if (conf && pw !== conf) {
                err.hidden = false;
                confInput.style.borderColor = 'var(--danger)';
            } else {
                err.hidden = true;
                confInput.style.borderColor = '';
            }
        }

        // Also check on password field change
        document.getElementById('password').addEventListener('input', checkConfirm);

        // Check if new password same as old — real-time AJAX
        let samePassTimer = null;
        const pwInput     = document.getElementById('password');
        const emailInput  = document.getElementById('email');

        pwInput.addEventListener('input', function() {
            clearTimeout(samePassTimer);
            hideSamePassError();
            samePassTimer = setTimeout(() => checkSamePassword(), 500);
        });

        function checkSamePassword() {
            const pw    = pwInput.value;
            const email = emailInput.value;
            const token = document.querySelector('input[name="token"]').value;

            if (!pw || pw.length < 6) return;

            fetch('{{ route("password.check.same") }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({ email, password: pw, token }),
            })
            .then(r => r.json())
            .then(data => {
                if (data.same) {
                    showSamePassError();
                } else {
                    hideSamePassError();
                }
            })
            .catch(err => {
                // Silent fail - if token is invalid/expired, just allow password change
                hideSamePassError();
            });
        }

        function showSamePassError() {
            const err = document.getElementById('same-pass-error');
            err.hidden = false;
            pwInput.style.borderColor = 'var(--danger)';
        }

        function hideSamePassError() {
            const err = document.getElementById('same-pass-error');
            err.hidden = true;
            pwInput.style.borderColor = '';
        }

        // Block submit if same password
        document.querySelector('form').addEventListener('submit', function(e) {
            const pw   = document.getElementById('password').value;
            const conf = document.getElementById('password_confirmation').value;
            if (pw !== conf) {
                e.preventDefault();
                document.getElementById('confirm-error').hidden = false;
                document.getElementById('password_confirmation').style.borderColor = 'var(--danger)';
            }
            if (!document.getElementById('same-pass-error').hidden) {
                e.preventDefault();
            }
        });

        function checkStrength(val) {
            const fill  = document.getElementById('strength-fill');
            const label = document.getElementById('strength-label');
            if (!val) { fill.style.width = '0'; label.textContent = ''; return; }

            let score = 0;
            if (val.length >= 8)               score++;
            if (/[A-Z]/.test(val))             score++;
            if (/[0-9]/.test(val))             score++;
            if (/[^A-Za-z0-9]/.test(val))      score++;

            const map = {
                1: { w:'25%', c:'#e05b5b', t:'Weak' },
                2: { w:'50%', c:'#e0a95b', t:'Fair' },
                3: { w:'75%', c:'#5ba8e0', t:'Good' },
                4: { w:'100%', c:'#57c75a', t:'Strong' },
            };
            const s = map[score] || map[1];
            fill.style.width      = s.w;
            fill.style.background = s.c;
            label.textContent     = s.t;
            label.style.color     = s.c;
        }
    </script>
</x-auth-page>
