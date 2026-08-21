<?php

use App\Models\DataSource;
use App\Models\SourceOwner;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public ?string $modal = null;

    public ?int $editingSourceId = null;

    public ?int $providerId = null;

    public string $sourceCode = '';

    public string $sourceName = '';

    public string $sourceType = '';

    public ?string $sourceDescription = null;

    public ?string $sourceContact = null;

    public ?string $sourceProvenanceUri = null;

    public ?string $message = null;

    public function mount(): void
    {
        $this->modal = request()->query('modal');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function openEdit(int $sourceId): void
    {
        $source = DataSource::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($sourceId);
        $this->authorize('update', $source);

        $this->editingSourceId = $source->id;
        $this->providerId = $source->source_owner_id;
        $this->sourceCode = $source->code;
        $this->sourceName = $source->name;
        $this->sourceType = $source->type;
        $this->sourceDescription = $source->description;
        $this->sourceContact = $source->contact;
        $this->sourceProvenanceUri = $source->provenance_uri;
        $this->modal = 'edit';
    }

    public function createDataSource(): void
    {
        $this->authorize('create', DataSource::class);

        $validated = Validator::make([
            'providerId' => $this->providerId,
            'sourceCode' => strtoupper(trim($this->sourceCode)),
            'sourceName' => $this->sourceName,
            'sourceType' => $this->sourceType,
            'sourceDescription' => $this->sourceDescription,
            'sourceContact' => $this->sourceContact,
            'sourceProvenanceUri' => $this->sourceProvenanceUri,
        ], [
            'providerId' => ['required', Rule::exists('source_owners', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'sourceCode' => ['required', 'string', 'max:100', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/', Rule::unique('data_sources', 'code')->where('country_code', config('health_financing.instance.country_code'))],
            'sourceName' => ['required', 'string', 'max:255'],
            'sourceType' => ['required', 'string', 'max:100'],
            'sourceDescription' => ['nullable', 'string', 'max:2000'],
            'sourceContact' => ['nullable', 'string', 'max:255'],
            'sourceProvenanceUri' => ['nullable', 'url', 'max:2048'],
        ])->validate();

        DataSource::create([
            'data_source_id' => (string) str()->uuid(),
            'source_owner_id' => $validated['providerId'],
            'country_code' => config('health_financing.instance.country_code'),
            'code' => $validated['sourceCode'],
            'name' => $validated['sourceName'],
            'type' => $validated['sourceType'],
            'description' => $validated['sourceDescription'],
            'status' => 'ACTIVE',
            'contact' => $validated['sourceContact'],
            'provenance_uri' => $validated['sourceProvenanceUri'],
        ]);

        $this->redirectRoute('administration.data-sources', ['created' => '1']);
    }

    public function updateDataSource(): void
    {
        $source = DataSource::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($this->editingSourceId);
        $this->authorize('update', $source);

        $validated = Validator::make([
            'sourceName' => $this->sourceName,
            'sourceType' => $this->sourceType,
            'sourceDescription' => $this->sourceDescription,
            'sourceContact' => $this->sourceContact,
            'sourceProvenanceUri' => $this->sourceProvenanceUri,
        ], [
            'sourceName' => ['required', 'string', 'max:255'],
            'sourceType' => ['required', 'string', 'max:100'],
            'sourceDescription' => ['nullable', 'string', 'max:2000'],
            'sourceContact' => ['nullable', 'string', 'max:255'],
            'sourceProvenanceUri' => ['nullable', 'url', 'max:2048'],
        ])->validate();

        $source->update([
            'name' => $validated['sourceName'],
            'type' => $validated['sourceType'],
            'description' => $validated['sourceDescription'],
            'contact' => $validated['sourceContact'],
            'provenance_uri' => $validated['sourceProvenanceUri'],
        ]);

        $this->redirectRoute('administration.data-sources', ['updated' => '1']);
    }

    #[\Livewire\Attributes\Computed]
    public function sources()
    {
        return DataSource::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', $search)
                        ->orWhere('code', 'like', $search)
                        ->orWhereHas('provider', fn ($query) => $query->where('name', 'like', $search));
                });
            })
            ->with('provider')
            ->withCount(['authorizationGrants', 'mappingRules', 'submissions'])
            ->orderBy('name')
            ->paginate(15);
    }

    #[\Livewire\Attributes\Computed]
    public function providers()
    {
        return SourceOwner::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->orderBy('name')
            ->get();
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', DataSource::class);

        return $this->view();
    }
}
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Data sources']]" />
        <x-layout.page-header eyebrow="System" title="Data sources" description="Register source systems and dataset series used by ingestion, authorization, and cross-walks.">
        <x-slot name="actions"><x-ui.button :href="route('administration.data-sources', ['modal' => 'create'])"><x-ui.icon name="plus" size="4" /> Add data source</x-ui.button></x-slot>
    </x-layout.page-header>

    @if (request()->query('created'))<x-ui.alert variant="success" title="Data source registered">The data source is now available for authorization grants and cross-walk rules.</x-ui.alert>@endif

    <div class="max-w-md"><x-data.search-input id="source-search" wire:model.live.debounce.300ms="search" placeholder="Name, code, or provider" /></div>
    <x-ui.panel title="Data source register" description="Operational systems and dataset series available for authorization.">
        @if ($this->sources->isEmpty())
            <x-ui.empty-state title="No data sources" description="Register a data source before creating an authorization grant." icon="sources" />
        @else
            <x-data.table class="hidden md:block"><table class="min-w-full divide-y divide-border text-left"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Data source</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Provider</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Operational use</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-right"><span class="sr-only">Actions</span></th></tr></thead><tbody class="divide-y divide-border">@foreach ($this->sources as $source)<tr wire:key="data-source-{{ $source->id }}"><td class="px-5 py-4"><p class="text-sm font-semibold text-foreground">{{ $source->name }}</p><p class="mt-1 font-mono text-xs text-muted">{{ $source->code }} · {{ $source->type }}</p></td><td class="px-5 py-4 text-sm text-muted">{{ $source->provider?->name ?? 'Provider not recorded' }}</td><td class="px-5 py-4 text-xs text-muted"><span class="block">{{ $source->authorization_grants_count }} grants · {{ $source->submissions_count }} submissions</span><span class="mt-1 block">{{ $source->mapping_rules_count }} cross-walk rules</span></td><td class="px-5 py-4"><x-ui.badge variant="{{ $source->status === 'ACTIVE' ? 'success' : 'neutral' }}">{{ str($source->status)->lower()->headline() }}</x-ui.badge></td><td class="whitespace-nowrap px-5 py-4 text-right"><x-ui.button type="button" size="compact" variant="secondary" wire:click="openEdit({{ $source->id }})">Edit</x-ui.button></td></tr>@endforeach</tbody></table></x-data.table>
            <div class="divide-y divide-border md:hidden">@foreach ($this->sources as $source)<article wire:key="mobile-data-source-{{ $source->id }}" class="space-y-3 p-5"><div class="flex items-start justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">{{ $source->name }}</h2><p class="mt-1 font-mono text-xs text-muted">{{ $source->code }} · {{ $source->type }}</p></div><x-ui.badge variant="{{ $source->status === 'ACTIVE' ? 'success' : 'neutral' }}">{{ str($source->status)->lower()->headline() }}</x-ui.badge></div><p class="text-sm text-muted">{{ $source->provider?->name ?? 'Provider not recorded' }}</p><p class="text-xs text-muted">{{ $source->authorization_grants_count }} grants · {{ $source->submissions_count }} submissions · {{ $source->mapping_rules_count }} cross-walk rules</p><x-ui.button type="button" size="sm" variant="secondary" wire:click="openEdit({{ $source->id }})">Edit data source</x-ui.button></article>@endforeach</div>
        @endif
        @if ($this->sources->hasPages())<div class="border-t border-border px-5 py-4"><x-ui.pagination :paginator="$this->sources" /></div>@endif
    </x-ui.panel>

    @if (in_array($modal, ['create', 'edit'], true))
        <x-ui.modal :title="$modal === 'edit' ? 'Edit data source' : 'Register data source'" description="Create the operational source identity used by grants, submissions, pipelines, and cross-walk rules." :close-url="route('administration.data-sources')">
            <form wire:submit="{{ $modal === 'edit' ? 'updateDataSource' : 'createDataSource' }}" class="space-y-4">
                <x-ui.select id="source-provider" label="Data provider" wire:model="providerId" :disabled="$modal === 'edit'" required><option value="">Select provider</option>@foreach ($this->providers as $provider)<option value="{{ $provider->id }}">{{ $provider->name }}</option>@endforeach</x-ui.select>
                <div class="grid gap-4 sm:grid-cols-2"><x-ui.input id="source-code" label="Data source code" hint="Stable uppercase identifier used by ingestion and cross-walk rules." wire:model="sourceCode" :readonly="$modal === 'edit'" required /><x-ui.input id="source-type" label="Type" placeholder="operational_system" wire:model="sourceType" required /></div>
                <x-ui.input id="source-name" label="Data source name" wire:model="sourceName" required />
                <x-ui.textarea id="source-description" label="Description" wire:model="sourceDescription" />
                <x-ui.input id="source-contact" label="Contact" wire:model="sourceContact" />
                <x-ui.input id="source-provenance" label="Provenance URI" type="url" wire:model="sourceProvenanceUri" />
                <div class="flex justify-end gap-2"><x-ui.button :href="route('administration.data-sources')" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit">{{ $modal === 'edit' ? 'Save changes' : 'Register data source' }}</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
