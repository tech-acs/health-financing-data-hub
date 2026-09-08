<x-guest-layout>
    <x-authentication-card wide>
        <x-slot name="logo">
            <x-authentication-card-logo />
        </x-slot>

        <div class="mb-8">
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-primary">First-run setup</p>
            <h1 class="mt-3 text-2xl font-semibold tracking-tight text-foreground">Set up this Data Hub</h1>
            <p class="mt-2 text-sm leading-6 text-muted">Choose the country this private deployment will serve. The country cannot be changed after installation.</p>
        </div>

        <x-validation-errors class="mb-5" />

        @if ($missingPrerequisites !== [])
            <x-ui.alert class="mb-5" variant="warning" title="Installation prerequisites missing">
                <p>Required seed data must be loaded before the first administrator can be created.</p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    @foreach ($missingPrerequisites as $missingPrerequisite)
                        <li>{{ $missingPrerequisite }}</li>
                    @endforeach
                </ul>
                <p class="mt-2">Run <code>php artisan db:seed</code>, then reload this page.</p>
            </x-ui.alert>
        @endif

        <form method="POST" action="{{ route('installation.store') }}" class="space-y-6">
            @csrf

            <div class="grid gap-6 xl:grid-cols-2">
                <section class="space-y-5 rounded-md border border-border bg-surface-muted/30 p-5" aria-labelledby="country-settings-heading">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[0.16em] text-primary">Deployment identity</p>
                        <h2 id="country-settings-heading" class="mt-2 text-lg font-semibold text-foreground">Country and preferences</h2>
                        <p class="mt-1 text-sm leading-6 text-muted">These settings establish the country context and default presentation for this deployment.</p>
                    </div>

                    <x-ui.select id="country_code" name="country_code" label="Country" required>
                        <option value="">Select a country</option>
                        @foreach ($countries as $code => $country)
                            <option value="{{ $code }}" @selected(old('country_code') === $code)>{{ $country['name'] }} ({{ $code }})</option>
                        @endforeach
                    </x-ui.select>

                    <x-ui.input id="instance_name" name="instance_name" label="Deployment name" :value="old('instance_name')" placeholder="Optional" />

                    <x-ui.select id="default_locale" name="default_locale" label="Default language" required>
                        <option value="en" @selected(old('default_locale', 'en') === 'en')>English</option>
                    </x-ui.select>

                    <x-ui.select id="timezone" name="timezone" label="Timezone" required>
                        <option value="UTC">UTC</option>
                        @foreach ($timezones as $timezone)
                            <option value="{{ $timezone }}" @selected(old('timezone') === $timezone)>{{ $timezone }}</option>
                        @endforeach
                    </x-ui.select>

                    <div class="grid gap-5 sm:grid-cols-2">
                        <x-ui.input id="currency_code" name="currency_code" label="Reporting currency" :value="old('currency_code')" placeholder="Uses country default" maxlength="3" />
                        <x-ui.select id="fiscal_year_start_month" name="fiscal_year_start_month" label="Fiscal year starts">
                            <option value="">January</option>
                            @foreach (range(1, 12) as $month)
                                <option value="{{ $month }}" @selected((string) old('fiscal_year_start_month') === (string) $month)>{{ date('F', mktime(0, 0, 0, $month, 1)) }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </section>

                <section class="space-y-5 rounded-md border border-border bg-surface-muted/30 p-5" aria-labelledby="administrator-heading">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[0.16em] text-primary">Access and governance</p>
                        <h2 id="administrator-heading" class="mt-2 text-lg font-semibold text-foreground">Initial administrator</h2>
                        <p class="mt-1 text-sm leading-6 text-muted">This account will manage users, permissions, and country-specific source configuration.</p>
                    </div>

                    <x-ui.input id="name" name="name" label="Full name" :value="old('name')" required autocomplete="name" />
                    <x-ui.input id="email" name="email" label="Email address" type="email" :value="old('email')" required autocomplete="username" />
                    <x-ui.input id="password" name="password" label="Password" type="password" required autocomplete="new-password" />
                    <x-ui.input id="password_confirmation" name="password_confirmation" label="Confirm password" type="password" required autocomplete="new-password" />
                </section>
            </div>

            <div class="flex justify-end border-t border-border pt-6">
                <x-ui.button class="w-full sm:w-auto sm:min-w-48" type="submit">
                    <span>Install Data Hub</span>
                    <x-ui.icon name="arrow-right" size="4" />
                </x-ui.button>
            </div>
        </form>
    </x-authentication-card>
</x-guest-layout>
