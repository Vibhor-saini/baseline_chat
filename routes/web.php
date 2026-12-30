<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\Users\Index as UsersIndex;
use App\Livewire\Admin\Users\Create as UsersCreate;
use App\Livewire\Admin\Users\Edit as UsersEdit;
use App\Livewire\Admin\Users\Import as UsersImport;
use App\Livewire\Chat\Index as ChatIndex;

use App\Http\Controllers\PresenceController;
use App\Http\Controllers\LinkPreviewController;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('chat.index');
    }
    return view('auth.login');
});

// ── Account suspended page (no auth required — user is logged out already) ──
Route::get('/account-suspended', function () {
    return view('auth.account-suspended');
})->name('account.suspended');

// ── Authenticated routes — check user is active on every request ──────────
Route::middleware(['auth', 'active'])->group(function () {

    // Presence ping — updates last_seen, called by chat.js
    Route::post('/presence/ping', [PresenceController::class, 'ping'])->name('presence.ping');
    Route::post('/chat/delivered', [PresenceController::class, 'delivered'])->name('chat.delivered');

    // Card (title, picture) for the first link in a chat message
    Route::post('/chat/messages/{message}/link-preview', [LinkPreviewController::class, 'store'])
        ->whereNumber('message')
        ->middleware('throttle:30,1')
        ->name('chat.link-preview');

    // AI: improve or translate a text. Each person gets a fair share of the limit.
    Route::middleware('throttle:15,1,ai')->group(function () {
        Route::post('/chat/ai/write', [\App\Http\Controllers\AiController::class, 'write'])->name('chat.ai.write');
        Route::post('/chat/ai/dictate', [\App\Http\Controllers\AiController::class, 'dictate'])->name('chat.ai.dictate');
        Route::post('/chat/messages/{message}/translate', [\App\Http\Controllers\AiController::class, 'translate'])
            ->whereNumber('message')->name('chat.ai.translate');
        Route::post('/chat/messages/{message}/tasks', [\App\Http\Controllers\AiController::class, 'task'])
            ->whereNumber('message')->name('chat.ai.tasks');
        Route::post('/chat/messages/{message}/voice-text', [\App\Http\Controllers\AiController::class, 'voice'])
            ->whereNumber('message')->name('chat.ai.voice');
        Route::post('/chat/messages/{message}/replies', [\App\Http\Controllers\AiController::class, 'replies'])
            ->whereNumber('message')->name('chat.ai.replies');
        Route::post('/chat/{conversation}/summary', [\App\Http\Controllers\AiController::class, 'summary'])
            ->whereNumber('conversation')->name('chat.ai.summary');
    });

    // ── Admin routes ──────────────────────────────────────────────────────
    Route::middleware('admin')->group(function () {

        Route::get('/dashboard', Dashboard::class)
            ->name('dashboard');

        Route::get('/users', UsersIndex::class)
            ->name('users.index');

        Route::get('/users/create', UsersCreate::class)
            ->name('users.create');

        Route::get('/users/import', UsersImport::class)
            ->name('users.import');

        Route::get('/users/{user}/edit', UsersEdit::class)
            ->name('users.edit');

        Route::get('/teams/manage', \App\Livewire\Admin\Teams::class)
            ->name('teams.manage');

        Route::get('/reports', \App\Livewire\Admin\Reports::class)
            ->name('reports.index');

        Route::get('/activity', \App\Livewire\Admin\Activity::class)
            ->name('activity.index');

        Route::get('/reports/{report}/file', [\App\Http\Controllers\ChatFileController::class, 'reported'])
            ->whereNumber('report')
            ->name('reports.file');
    });

    // ── Regular user routes ───────────────────────────────────────────────
    // Admins see everyone's hours, the others only their own
    Route::get('/tod-report', \App\Livewire\TodReport::class)->name('tod.report');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::post('/profile/avatar', [ProfileController::class, 'uploadAvatar'])->name('profile.avatar');

    Route::get('/chat', ChatIndex::class)->name('chat.index');
    // The same page with the list of groups or teams
    Route::get('/groups', ChatIndex::class)->name('chat.groups');
    Route::get('/teams', ChatIndex::class)->name('chat.teams');

    // A group's invite link: the chat page asks before joining. The code goes along in
    // the session, so it doesn't stay in the address bar.
    Route::get('/join/{code}', function (string $code) {
        session(['join' => $code]);
        return redirect()->route('chat.index');
    })
        ->where('code', '[A-Za-z0-9]+')
        ->name('chat.join');

    // Photo, file or voice message sent in a group (members only)
    Route::get('/chat/files/{message}', \App\Http\Controllers\ChatFileController::class)
        ->whereNumber('message')
        ->name('chat.file');
    Route::get('/chat/thread-files/{reply}', [\App\Http\Controllers\ChatFileController::class, 'thread'])
        ->whereNumber('reply')
        ->name('chat.thread-file');

    // Download a chat as a text file
    Route::get('/chat/{conversation}/export', \App\Http\Controllers\ChatExportController::class)
        ->whereNumber('conversation')
        ->middleware('throttle:10,1')
        ->name('chat.export');

    Route::get('/user/{user}/profile-card', [ProfileController::class, 'cardData'])
        ->name('user.profile-card');
});

require __DIR__ . '/auth.php';

// Password strength check — secured with token validation
// Only allows checking password during active password reset flow
Route::post('/check-password-match', function (\Illuminate\Http\Request $request) {
    $request->validate([
        'token' => 'required',
        'email' => 'required|email',
        'password' => 'required|min:8',
    ]);

    // Verify the password reset token is valid
    $tokenRecord = \Illuminate\Support\Facades\DB::table('password_reset_tokens')
        ->where('email', $request->email)
        ->first();

    // If no valid token exists, deny the check (prevents oracle attack)
    if (!$tokenRecord) {
        return response()->json(['same' => false]);
    }

    // Verify the token matches and hasn't expired
    if (!\Illuminate\Support\Facades\Hash::check($request->token, $tokenRecord->token)) {
        return response()->json(['same' => false]);
    }

    // Check if token is expired (tokens expire after 60 minutes by default)
    $expiresAt = \Carbon\Carbon::parse($tokenRecord->created_at)->addMinutes(60);
    if (now()->isAfter($expiresAt)) {
        return response()->json(['same' => false]);
    }

    // Token is valid - now check if new password matches old password
    $user = \App\Models\User::where('email', $request->email)->first();
    if ($user && \Illuminate\Support\Facades\Hash::check($request->password, $user->password)) {
        return response()->json(['same' => true]);
    }

    return response()->json(['same' => false]);
})->middleware('throttle:30,1')->name('password.check.same');
