<?php

declare(strict_types=1);

use App\Enums\PresentationAccessLevel;
use App\Enums\PresentationModule;
use App\Services\PresentationModuleService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public array $accessLevels = [];

    public array $enabled = [];

    public array $matrixViews = [];

    public ?string $message = null;

    private PresentationModuleService $moduleService;

    public function boot(PresentationModuleService $moduleService): void
    {
        $this->moduleService = $moduleService;
    }

    public function mount(): void
    {
        foreach ($this->moduleService->definitions() as $module => $definition) {
            $setting = $this->moduleService->setting($module);
            $this->accessLevels[$module] = $setting->getRawOriginal('access_level');
            $this->enabled[$module] = $setting->enabled;

            if ($module === PresentationModule::MatrixTables->value) {
                $this->matrixViews = $this->moduleService->matrixViews();
            }
        }
    }

    public function save(): void
    {
        $this->authorize('manage:presentation-modules');
        $this->validate([
            'accessLevels' => ['array'],
            'accessLevels.*' => ['required', 'string', 'in:public,authenticated'],
            'enabled' => ['array'],
            'enabled.*' => ['boolean'],
            'matrixViews' => ['array'],
            'matrixViews.*' => ['boolean'],
        ]);

        $changes = [];
        foreach ($this->moduleService->definitions() as $module => $definition) {
            $changes[$module] = [
                'enabled' => (bool) ($this->enabled[$module] ?? false),
                'access_level' => $this->accessLevels[$module] ?? PresentationAccessLevel::Public->value,
            ];

            if ($module === PresentationModule::MatrixTables->value) {
                $changes[$module]['matrix_views'] = $this->matrixViews;
            }
        }

        $this->moduleService->update(auth()->user(), $changes);
        $this->message = 'Module access settings saved.';
    }

    public function render(): mixed
    {
        $this->authorize('manage:presentation-modules');

        return $this->view();
    }

    #[Computed]
    public function definitions(): array
    {
        return $this->moduleService->definitions();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Presentation & exports'], ['label' => 'Module access']]" />
    <x-layout.page-header eyebrow="System" title="Module access" description="Control which Last Mile modules are available and who may access them.">
    </x-layout.page-header>
    @if ($message)<x-ui.alert variant="success" title="Settings saved">{{ $message }}</x-ui.alert>@endif
    <x-ui.panel title="Last Mile modules" description="Modules are enabled for guests by default. Change a module to authenticated when its published evidence requires a signed-in, permissioned audience.">
        <form id="presentation-module-form" wire:submit="save" class="divide-y divide-border">
            @foreach ($this->definitions as $module => $definition)
                <fieldset class="grid gap-4 py-5 first:pt-0 last:pb-0 lg:grid-cols-[minmax(0,1fr)_12rem_12rem] lg:items-center">
                    <legend class="sr-only">{{ $definition['label'] }}</legend>
                    <div><h2 class="text-sm font-semibold text-foreground">{{ $definition['label'] }}</h2><p class="mt-1 max-w-2xl text-sm leading-6 text-muted">{{ $definition['description'] }}</p><p class="mt-2 text-xs text-muted">View permission: <span class="font-mono text-primary-strong">{{ $definition['permission'] }}</span></p></div>
                    <x-ui.checkbox label="Enabled" wire:model="enabled.{{ $module }}" />
                    <x-ui.select id="access-level-{{ $module }}" label="Audience" wire:model="accessLevels.{{ $module }}">
                        <option value="public">Guest / public</option>
                        <option value="authenticated">Authenticated users</option>
                    </x-ui.select>
                    @if ($module === PresentationModule::MatrixTables->value)
                        <div class="lg:col-span-3"><p class="text-sm font-medium text-foreground">Available matrix views</p><p class="mt-1 text-xs text-muted">Choose which standard SHA cross-tabulations users can open.</p><div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4"><x-ui.checkbox label="HC by HP" wire:model="matrixViews.hc_hp" /><x-ui.checkbox label="HP by HF" wire:model="matrixViews.hp_hf" /><x-ui.checkbox label="HC by HF" wire:model="matrixViews.hc_hf" /><x-ui.checkbox label="FS by HF" wire:model="matrixViews.fs_hf" /><x-ui.checkbox label="FA by HF" wire:model="matrixViews.fa_hf" /><x-ui.checkbox label="FP by HP" wire:model="matrixViews.fp_hp" /><x-ui.checkbox label="Age by HC" wire:model="matrixViews.age_hc" /><x-ui.checkbox label="Sex by HC" wire:model="matrixViews.sex_hc" /><x-ui.checkbox label="SES by HC" wire:model="matrixViews.ses_hc" /><x-ui.checkbox label="Disease by HC" wire:model="matrixViews.dis_hc" /><x-ui.checkbox label="HK by HP" wire:model="matrixViews.hk_hp" /></div></div>
                    @endif
                </fieldset>
            @endforeach
            <div class="flex justify-end pt-5"><x-ui.button type="submit">Save access settings</x-ui.button></div>
        </form>
    </x-ui.panel>
</div>
