<x-guest-layout>
    <x-authentication-card>
        <x-slot name="logo">
            <x-authentication-card-logo />
        </x-slot>

        <div class="mb-8">
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-primary">Welcome back</p>
            <h1 class="mt-3 text-2xl font-semibold tracking-tight text-foreground">Sign in to the Data Hub</h1>
            <p class="mt-2 text-sm leading-6 text-muted">Continue your work across source data, SHA 2011 accounts, and governed publication.</p>
        </div>

        <x-validation-errors class="mb-5" />

        @session('status')
            <div role="status" class="mb-5 rounded-md border border-success/30 bg-success/5 px-4 py-3 text-sm text-success">
                {{ $value }}
            </div>
        @endsession

        <form method="POST" action="{{ route('login') }}">
            @csrf

            <x-ui.input id="email" label="{{ __('Email address') }}" type="email" name="email" :value="old('email')" required autofocus autocomplete="username" />

            <x-ui.input id="password" class="mt-5" label="{{ __('Password') }}" type="password" name="password" required autocomplete="current-password" />

            <div class="mt-5 flex items-center justify-between gap-4">
                <x-ui.checkbox id="remember_me" name="remember" label="{{ __('Remember me') }}" />

                @if (Route::has('password.request'))
                    <a class="rounded text-sm font-medium text-primary underline-offset-4 hover:text-primary-strong hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" href="{{ route('password.request') }}">
                        {{ __('Forgot password?') }}
                    </a>
                @endif
            </div>

            <x-ui.button class="mt-7 w-full" type="submit">
                <span>
                    {{ __('Log in') }}
                </span>
                <x-ui.icon name="arrow-right" size="4" />
            </x-ui.button>
        </form>

        @if (Route::has('register'))
            <p class="mt-7 border-t border-border pt-5 text-center text-sm text-muted">
                Need an account?
                <a class="font-semibold text-primary underline-offset-4 hover:text-primary-strong hover:underline" href="{{ route('register') }}">Create one</a>
            </p>
        @endif
    </x-authentication-card>
</x-guest-layout>
