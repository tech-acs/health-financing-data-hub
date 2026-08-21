<x-guest-layout>
    <x-authentication-card>
        <x-slot name="logo">
            <x-authentication-card-logo />
        </x-slot>

        <div class="mb-8">
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-primary">New workspace access</p>
            <h1 class="mt-3 text-2xl font-semibold tracking-tight text-foreground">Create your Data Hub account</h1>
            <p class="mt-2 text-sm leading-6 text-muted">Set up your account to participate in governed health-financing data work.</p>
        </div>

        <x-validation-errors class="mb-5" />

        <form method="POST" action="{{ route('register') }}">
            @csrf

            <x-ui.input id="name" label="{{ __('Full name') }}" type="text" name="name" :value="old('name')" required autofocus autocomplete="name" />

            <x-ui.input id="email" class="mt-5" label="{{ __('Email address') }}" type="email" name="email" :value="old('email')" required autocomplete="username" />

            <x-ui.input id="password" class="mt-5" label="{{ __('Password') }}" type="password" name="password" required autocomplete="new-password" />

            <x-ui.input id="password_confirmation" class="mt-5" label="{{ __('Confirm password') }}" type="password" name="password_confirmation" required autocomplete="new-password" />

            @if (Laravel\Jetstream\Jetstream::hasTermsAndPrivacyPolicyFeature())
                <div class="mt-6 rounded-md border border-border bg-surface-muted p-4">
                    <label for="terms" class="flex items-start gap-3 text-sm leading-5 text-muted">
                        <input name="terms" id="terms" type="checkbox" required class="mt-0.5 rounded border-border text-primary focus:ring-primary">
                        <span>
                            {!! __('I agree to the :terms_of_service and :privacy_policy', [
                                    'terms_of_service' => '<a target="_blank" href="'.route('terms.show').'" class="font-medium text-primary underline-offset-4 hover:text-primary-strong hover:underline">'.__('Terms of Service').'</a>',
                                    'privacy_policy' => '<a target="_blank" href="'.route('policy.show').'" class="font-medium text-primary underline-offset-4 hover:text-primary-strong hover:underline">'.__('Privacy Policy').'</a>',
                            ]) !!}
                        </span>
                    </label>
                </div>
            @endif

            <x-ui.button class="mt-7 w-full" type="submit">
                <span>
                    {{ __('Register') }}
                </span>
                <x-ui.icon name="arrow-right" size="4" />
            </x-ui.button>
        </form>

        <p class="mt-7 border-t border-border pt-5 text-center text-sm text-muted">
            Already registered?
            <a class="font-semibold text-primary underline-offset-4 hover:text-primary-strong hover:underline" href="{{ route('login') }}">Sign in</a>
        </p>
    </x-authentication-card>
</x-guest-layout>
