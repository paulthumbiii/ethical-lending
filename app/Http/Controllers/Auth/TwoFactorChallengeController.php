<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditTrail;
use App\Models\User;
use App\Notifications\StaffTwoFactorOtpNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

final class TwoFactorChallengeController extends Controller
{
    public function create(): View|RedirectResponse
    {
        if (! session()->has('auth.2fa.user_id')) {
            return redirect()->route('login');
        }

        $user = User::find(session('auth.2fa.user_id'));
        if ($user === null) {
            session()->forget('auth.2fa.user_id');
            return redirect()->route('login');
        }

        return view('auth.two-factor-challenge', [
            'user' => $user,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (! session()->has('auth.2fa.user_id')) {
            return redirect()->route('login');
        }

        $user = User::find(session('auth.2fa.user_id'));
        if ($user === null) {
            session()->forget('auth.2fa.user_id');
            return redirect()->route('login');
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'size:6'],
        ]);

        if ($user->two_factor_expires_at === null || $user->two_factor_expires_at->isPast()) {
            return back()->withErrors(['code' => 'The verification code has expired. Please request a new one.']);
        }

        $typedHash = hash('sha256', trim((string) $validated['code']));

        if (! hash_equals((string) $user->two_factor_code, $typedHash)) {
            return back()->withErrors(['code' => 'The verification code is incorrect. Check it and try again.']);
        }

        // Second factor succeeded: clear code and finalize session
        $user->update([
            'two_factor_code'       => null,
            'two_factor_expires_at' => null,
        ]);

        Auth::login($user, (bool) session('auth.2fa.remember', false));

        session()->forget(['auth.2fa.user_id', 'auth.2fa.remember', 'demo_otp']);
        $request->session()->regenerate();

        AuditTrail::create([
            'user_id'        => $user->id,
            'action'         => 'STAFF_2FA_AUTHENTICATED',
            'auditable_type' => User::class,
            'auditable_id'   => $user->id,
            'old_values'     => null,
            'new_values'     => ['role' => $user->getRoleNames()->first() ?? 'staff'],
            'ip_address'     => $request->ip() ?? '127.0.0.1',
            'user_agent'     => $request->userAgent() ?? 'System/CLI',
        ]);

        return redirect()->route('lender.dashboard');
    }

    public function resend(Request $request): RedirectResponse
    {
        if (! session()->has('auth.2fa.user_id')) {
            return redirect()->route('login');
        }

        $user = User::find(session('auth.2fa.user_id'));
        if ($user === null) {
            session()->forget('auth.2fa.user_id');
            return redirect()->route('login');
        }

        $otp = (string) random_int(100000, 999999);

        $user->update([
            'two_factor_code'       => hash('sha256', $otp),
            'two_factor_expires_at' => now()->addMinutes(10),
        ]);

        if (app()->environment(['local', 'testing'])) {
            session(['demo_otp' => $otp]);
        }

        $user->notify(new StaffTwoFactorOtpNotification($otp));

        return back()->with('status', 'A new verification code has been sent.');
    }
}