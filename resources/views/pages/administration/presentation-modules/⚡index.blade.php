<?php

declare(strict_types=1);

use App\Enums\PresentationAccessLevel;
use App\Services\PresentationModuleService;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public array $accessLevels = [];

    public array $enabled = [];

    public ?string $message = null;

    private PresentationModuleService $moduleService;

    public function boot(PresentationModuleService $moduleService): void
    {
        $this->moduleService = $moduleService;
    }

    public function mount(): void
    {
        foreach ($this->moduleService->navigation() as $module) {
            $this->accessLevels[$module['module']] = $module['access_level'];
            $this->enabled[$module['module']] = $module['enabled'];
        }
        foreach ($this->moduleService->definitions() as $module => $definition) {
            $setting = $this->moduleService->setting($module);
            $this->accessLevels[$module] = $setting->getRawOriginal('access_level');
            $this->enabled[$module] = $setting->enabled;
        }
    }

    public function save(): void
    {
        $this->authorize('manage presentation modules');
        $this->validate([
            'accessLevels' => ['array'],
            'accessLevels.*' => ['required', 'string', 'in:public,authenticated'],
            'enabled' => ['array'],
            'enabled.*' => ['boolean'],
        ]);

        $changes = [];
        foreach ($this->moduleService->definitions() as $module => $definition) {
            $changes[$module] = ['enabled' => (bool) ($this->enabled[$module] ?? false), 'access_level' => $this->accessLevels[$module] ?? PresentationAccessLevel::Public->value];
        }
        $this->moduleService->update(auth()->user(), $changes);
        $this->message = 'Presentation module access saved.';
    }

    #[Computed]
    public function definitions(): array
    {
        return $this->moduleService->definitions();
    }

    public function render(): mixed
    {
        $this->authorize('manage presentation modules');

        return $this->view();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Presentation & dissemination'], ['label' => 'Module access']]" />
    <x-layout.page-header eyebrow="System" title="Presentation & dissemination" description="Control which Last Mile modules are available and who may access them.">
        <x-slot name="actions"><x-ui.button type="submit" form="presentation-module-form"><x-ui.icon name="save" size="4" /> Save access settings</x-ui.button></x-slot>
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
                </fieldset>
            @endforeach
        </form>
    </x-ui.panel>
    <x-ui.alert variant="info" title="Governance boundary">Changing access does not alter approved health financing evidence. Every presentation route and download applies the same access decision, country scope, release eligibility, and disclosure rules.</x-ui.alert>
</div>
