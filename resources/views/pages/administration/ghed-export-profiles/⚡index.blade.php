<?php

use App\Models\GhedExportProfile;
use App\Models\GhedSubmissionPackage;
use App\Models\StatisticalReleasePackage;
use App\Models\ShaAccount;
use App\Models\User;
use App\Services\GhedExportProfileService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    public $questionnaire;
    public string $name = 'WHO GHED questionnaire';
    public string $version = '';
    public string $source = 'WHO GHED';
    public string $edition = '';
    public string $effectiveFrom = '';
    public string $effectiveUntil = '';
    public ?int $statisticalReleasePackageId = null;
    public ?int $shaAccountId = null;
    public string $requiredCells = '';
    public string $mappings = '[]';

    public function mount(): void
    {
        $this->authorize('manage:ghed-export-profiles');
        $this->statisticalReleasePackageId = StatisticalReleasePackage::query()->where('status', 'APPROVED')->where('is_current', true)->latest('decided_at')->value('id');
        $this->shaAccountId = ShaAccount::query()->where('status', 'APPROVED')->latest('decided_at')->value('id');
    }

    public function register(): void
    {
        $this->validate([
            'questionnaire' => ['required', 'file', 'mimes:csv,xlsx', 'max:10240'],
            'name' => ['required', 'string', 'max:255'],
            'version' => ['required', 'string', 'max:50'],
            'source' => ['required', 'string', 'max:255'],
            'edition' => ['required', 'string', 'max:50'],
            'effectiveFrom' => ['required', 'date'],
            'effectiveUntil' => ['required', 'date', 'after_or_equal:effectiveFrom'],
            'statisticalReleasePackageId' => ['required', 'integer', 'exists:statistical_release_packages,id'],
            'shaAccountId' => ['required', 'integer', 'exists:sha_accounts,id'],
            'requiredCells' => ['required', 'string'],
            'mappings' => ['required', 'json'],
        ]);
        $administrator = User::query()->findOrFail((int) Auth::id());
        $requiredCells = array_values(array_filter(array_map('trim', explode(',', $this->requiredCells))));
        app(GhedExportProfileService::class)->register($administrator, $this->questionnaire, [
            'name' => $this->name, 'version' => $this->version, 'source' => $this->source, 'edition' => $this->edition,
            'effective_from' => $this->effectiveFrom, 'effective_until' => $this->effectiveUntil, 'statistical_release_package_id' => $this->statisticalReleasePackageId, 'sha_account_id' => $this->shaAccountId,
            'required_cells' => $requiredCells, 'mappings' => json_decode($this->mappings, true, 512, JSON_THROW_ON_ERROR),
        ]);
        $this->reset(['questionnaire', 'version', 'edition', 'effectiveFrom', 'effectiveUntil', 'requiredCells', 'mappings']);
    }

    public function activate(int $profileId): void
    {
        $administrator = User::query()->findOrFail((int) Auth::id());
        app(GhedExportProfileService::class)->activate($administrator, GhedExportProfile::query()->findOrFail($profileId));
    }
};
?>

<div class="py-8"><div class="max-w-7xl mx-auto px-6 space-y-6">
        <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Presentation & exports'], ['label' => 'WHO GHED profiles']]" />
        <x-layout.page-header eyebrow="Analytics & Publication" title="Versioned GHED profiles" description="Register an authoritative questionnaire and map approved SHA outputs without changing the release."><x-slot name="actions"><form method="POST" action="{{ route('administration.ghed-submissions.generate') }}">@csrf<x-ui.button type="submit"><x-ui.icon name="download" size="4" /> Generate submission ZIP</x-ui.button></form></x-slot></x-layout.page-header>
        <x-ui.panel title="Register profile version" description="Only CSV and XLSX questionnaire files up to 10 MB are accepted.">
            <form wire:submit="register" class="grid gap-4 md:grid-cols-2">
                <x-ui.input wire:model="name" label="Profile name" />
                <x-ui.input wire:model="version" label="Version" placeholder="2024-v1" />
                <x-ui.input wire:model="source" label="Authoritative source" />
                <x-ui.input wire:model="edition" label="Edition" placeholder="2024" />
                <x-ui.input wire:model="effectiveFrom" type="date" label="Effective from" />
                <x-ui.input wire:model="effectiveUntil" type="date" label="Effective until" />
                <x-ui.select wire:model="statisticalReleasePackageId" label="Approved release package">
                    @foreach (StatisticalReleasePackage::query()->where('status', 'APPROVED')->where('is_current', true)->pluck('version', 'id') as $id => $version)
                        <option value="{{ $id }}">{{ $version }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.select wire:model="shaAccountId" label="Released SHA output">
                    @foreach (ShaAccount::query()->where('status', 'APPROVED')->pluck('account_id', 'id') as $id => $accountId)
                        <option value="{{ $id }}">{{ $accountId }}</option>
                    @endforeach
                </x-ui.select>
                <x-ui.input wire:model="requiredCells" label="Required cells" hint="Comma-separated questionnaire cell IDs." />
                <x-ui.input type="file" wire:model="questionnaire" label="Questionnaire file" accept=".csv,.xlsx" />
                <x-ui.textarea wire:model="mappings" label="Mappings JSON" hint="Each mapping needs target, source, valuation, unit, and period." />
                <div><x-ui.button type="submit">Register draft</x-ui.button></div>
            </form>
        </x-ui.panel>
        <x-ui.panel title="Profile history" description="Active profiles are immutable. Replacements create new versions.">
            <div class="divide-y divide-border">@forelse (GhedExportProfile::query()->latest()->get() as $profile)<div class="flex flex-wrap items-center justify-between gap-4 py-4"><div><p class="font-medium text-foreground">{{ $profile->name }} {{ $profile->version }}</p><p class="text-sm text-muted">{{ $profile->source }} · {{ $profile->status }} · {{ $profile->questionnaire_checksum }}</p></div><div>@if ($profile->status === 'DRAFT')<x-ui.button wire:click="activate({{ $profile->id }})" variant="secondary">Activate</x-ui.button>@else<span class="text-sm text-success">Usable for submission</span>@endif</div></div>@empty<x-ui.empty-state title="No GHED profiles" description="Register the authoritative questionnaire to begin." icon="file" />@endforelse</div>
        </x-ui.panel>
        <x-ui.panel title="Submission packages" description="Generated ZIPs retain the exact release, profile, mapping report, and checksums used."><div class="divide-y divide-border">@forelse (GhedSubmissionPackage::query()->latest()->limit(25)->get() as $package)<div class="flex flex-wrap items-center justify-between gap-4 py-4"><div><p class="font-medium text-foreground">{{ $package->release_version }} · {{ $package->profile_version }}</p><p class="text-sm text-muted">{{ $package->status }} · {{ $package->created_at?->toDateTimeString() }} · {{ $package->failure_reason ?? $package->checksum }}</p></div>@if ($package->status === 'GENERATED')<x-ui.button variant="secondary" :href="route('administration.ghed-submissions.download', $package)">Download ZIP</x-ui.button>@endif</div>@empty<x-ui.empty-state title="No submission packages" description="Generate a package from an active compatible profile." icon="download" />@endforelse</div></x-ui.panel>
</div></div>
