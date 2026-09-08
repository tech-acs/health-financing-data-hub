<?php

use App\Models\SdmxMappingProfile;
use App\Models\User;
use App\Services\SdmxMappingProfileService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

new class extends Component
{
    public string $name = '';
    public string $version = '';
    public string $codelists = '{"OBS_STATUS":["PASS","PARTIAL"]}';

    public function mount(): void
    {
        Gate::authorize('manage:sdmx-mapping-profiles');
    }

    public function save(): void
    {
        $this->validate(['name' => ['required', 'string', 'max:255'], 'version' => ['required', 'string', 'max:50'], 'codelists' => ['required', 'json']]);
        $administrator = User::query()->findOrFail((int) Auth::id());
        app(SdmxMappingProfileService::class)->create($administrator, [
            'name' => $this->name,
            'version' => $this->version,
            'mapping' => ['dimensions' => ['REF_AREA' => 'geography', 'INDICATOR' => 'code', 'TIME_PERIOD' => 'period'], 'attributes' => ['UNIT_MEASURE' => 'unit', 'OBS_STATUS' => 'quality']],
            'codelists' => json_decode($this->codelists, true, 512, JSON_THROW_ON_ERROR),
        ]);
        $this->reset(['name', 'version']);
    }

    public function activate(int $profileId): void
    {
        $profile = SdmxMappingProfile::query()->findOrFail($profileId);
        $administrator = User::query()->findOrFail((int) Auth::id());
        app(SdmxMappingProfileService::class)->activate($administrator, $profile);
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Presentation & exports'], ['label' => 'SDMX mapping profiles']]" />
    <x-layout.page-header eyebrow="System" title="SDMX mapping profiles" description="Configure versioned mappings for governed SDMX indicator exports." />
        <x-ui.card>
            <form wire:submit="save" class="grid gap-4 md:grid-cols-3">
                <x-ui.input wire:model="name" label="Profile name" />
                <x-ui.input wire:model="version" label="Version" />
                <x-ui.input wire:model="codelists" label="Codelists JSON" />
                <div><x-ui.button type="submit">Create draft</x-ui.button></div>
            </form>
        </x-ui.card>
        <x-ui.card>
            <div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr><th class="text-left">Name</th><th class="text-left">Version</th><th class="text-left">Status</th><th></th></tr></thead><tbody>
                @foreach (SdmxMappingProfile::query()->latest()->get() as $profile)
                    <tr wire:key="profile-{{ $profile->id }}"><td>{{ $profile->name }}</td><td>{{ $profile->version }}</td><td>{{ $profile->status }}</td><td>@if ($profile->status !== 'ACTIVE') <x-ui.button wire:click="activate({{ $profile->id }})" variant="secondary">Activate</x-ui.button> @endif</td></tr>
                @endforeach
            </tbody></table></div>
        </x-ui.card>
</div>
