{{-- resources/views/auth/two-factor-challenge.blade.php --}}
<x-layouts.guest title="Two-Factor Authentication">
    <div class="grid min-h-screen lg:grid-cols-2">
        <section class="hidden flex-col justify-between bg-brand-900 p-12 text-brand-100 lg:flex">
            <div class="flex items-center gap-3">
                <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-accent-400 text-sm font-bold text-brand-900" aria-hidden="true">EL</span>
                <p class="text-lg font-semibold text-white">{{ config('app.name') }}</p>
            </div>
            <div>
                <p class="font-mono text-xs uppercase tracking-widest text-accent-400">Security Check</p>
                <h2 class="mt-3 max-w-sm text-4xl font-semibold leading-tight text-white">Dual-Factor Verification</h2>
                <p class="mt-4 max-w-sm">High-privilege personnel accounts require secondary verification to protect the loan ledger and approval desks.</p>
                <div class="mt-8 flex items-center gap-3 text-sm text-accent-400">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                    <span>Section 41 DPA 2019 Security Standard</span>
                </div>
            </div>
            <p class="text-xs text-brand-100/70">&copy; {{ config('app.name') }}. All rights reserved.</p>
        </section>

        <section class="flex items-center justify-center px-6 py-12">
            <div class="w-full max-w-sm">
                <div class="mb-4">
                    <span class="rounded-full bg-brand-50 px-2.5 py-0.5 text-xs font-semibold text-brand-700">Security verification</span>
                </div>
                <h1 class="text-2xl font-semibold">Enter your verification code</h1>
                <p class="mt-1 text-sm text-muted">
                    We sent a 6-digit code via SMS to your registered phone <strong class="text-ink font-mono tabular-nums">****{{ substr((string) $user->phone_number, -4) }}</strong>.
                </p>

                @if (session('status'))
                    <div class="mt-4 rounded-md border border-brand-500 bg-brand-50 p-3 text-sm text-brand-900" role="status">
                        {{ session('status') }}
                    </div>
                @endif

                @if (app()->environment(['local', 'testing']) && session('demo_otp'))
                    <div class="mt-4 rounded-md border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900">
                        <span class="font-semibold">Local demo OTP:</span> <span class="font-mono text-sm tracking-widest font-bold">{{ session('demo_otp') }}</span>
                    </div>
                @endif

                <form method="POST" action="{{ route('login.two-factor.store') }}" class="mt-6 space-y-4">
                    @csrf
                    <div>
                        <label for="code" class="block text-xs font-medium text-muted">6-digit code</label>
                        <input id="code" name="code" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" autofocus required autocomplete="one-time-code"
                               placeholder="123456"
                               class="mt-1 w-full rounded-md border border-line bg-white px-3 py-2 text-center font-mono text-xl tracking-widest focus:border-brand-600 focus:outline-none">
                        @error('code') <p class="mt-1 text-xs text-rose-700" role="alert">{{ $message }}</p> @enderror
                    </div>

                    <x-button type="submit" class="w-full">Verify & continue</x-button>
                </form>

                <div class="mt-6 flex items-center justify-between border-t border-line pt-4 text-xs">
                    <form method="POST" action="{{ route('login.two-factor.resend') }}">
                        @csrf
                        <button type="submit" class="font-medium text-brand-700 hover:underline">Resend code</button>
                    </form>

                    <a href="{{ route('login') }}" class="text-muted hover:text-ink">Back to sign in</a>
                </div>
            </div>
        </section>
    </div>
</x-layouts.guest>