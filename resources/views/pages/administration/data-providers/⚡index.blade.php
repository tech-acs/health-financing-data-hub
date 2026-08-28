<?php

use App\Models\SourceOwner;
use App\Models\SourceOwnerType;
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

    public ?int $editingOwnerId = null;

    public ?int $ownerTypeId = null;

    public string $ownerName = '';

    public ?string $ownerContact = null;

    public ?string $ownerProvenanceUri = null;

    public ?string $ownerEvidenceReference = null;

    public ?string $message = null;

    public function mount(): void
    {
        $this->modal = request()->query('modal');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->redirectRoute('administration.data-providers', ['modal' => 'create']);
    }

    public function openEdit(int $ownerId): void
    {
        $owner = SourceOwner::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($ownerId);
        $this->authorize('update', $owner);

        $this->editingOwnerId = $owner->id;
        $this->ownerTypeId = $owner->source_owner_type_id;
        $this->ownerName = $owner->name;
        $this->ownerContact = $owner->contact;
        $this->ownerProvenanceUri = $owner->provenance_uri;
        $this->ownerEvidenceReference = $owner->evidence_reference;
        $this->modal = 'edit';
    }

    public function createOwner(): void
    {
        $this->authorize('create', \App\Models\SourceOwner::class);

        $validated = Validator::make([
            'ownerTypeId' => $this->ownerTypeId,
            'ownerName' => $this->ownerName,
            'ownerContact' => $this->ownerContact,
            'ownerProvenanceUri' => $this->ownerProvenanceUri,
            'ownerEvidenceReference' => $this->ownerEvidenceReference,
        ], [
            'ownerTypeId' => ['required', Rule::exists('source_owner_types', 'id')->where('is_active', true)],
            'ownerName' => ['required', 'string', 'max:255'],
            'ownerContact' => ['nullable', 'string', 'max:255'],
            'ownerProvenanceUri' => ['nullable', 'url', 'max:2048'],
            'ownerEvidenceReference' => ['nullable', 'string', 'max:255'],
        ])->validate();

        SourceOwner::create([
            'country_code' => config('health_financing.instance.country_code'),
            'source_owner_type_id' => $validated['ownerTypeId'],
            'name' => $validated['ownerName'],
            'contact' => $validated['ownerContact'],
            'provenance_uri' => $validated['ownerProvenanceUri'],
            'evidence_reference' => $validated['ownerEvidenceReference'],
        ]);

        $this->redirectRoute('administration.data-providers', ['created' => '1']);
    }

    public function updateOwner(): void
    {
        $owner = SourceOwner::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->findOrFail($this->editingOwnerId);
        $this->authorize('update', $owner);

        $validated = Validator::make([
            'ownerTypeId' => $this->ownerTypeId,
            'ownerName' => $this->ownerName,
            'ownerContact' => $this->ownerContact,
            'ownerProvenanceUri' => $this->ownerProvenanceUri,
            'ownerEvidenceReference' => $this->ownerEvidenceReference,
        ], [
            'ownerTypeId' => ['required', Rule::exists('source_owner_types', 'id')->where('is_active', true)],
            'ownerName' => ['required', 'string', 'max:255'],
            'ownerContact' => ['nullable', 'string', 'max:255'],
            'ownerProvenanceUri' => ['nullable', 'url', 'max:2048'],
            'ownerEvidenceReference' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $owner->update([
            'source_owner_type_id' => $validated['ownerTypeId'],
            'name' => $validated['ownerName'],
            'contact' => $validated['ownerContact'],
            'provenance_uri' => $validated['ownerProvenanceUri'],
            'evidence_reference' => $validated['ownerEvidenceReference'],
        ]);

        $this->redirectRoute('administration.data-providers', ['updated' => '1']);
    }

    #[\Livewire\Attributes\Computed]
    public function owners()
    {
        return SourceOwner::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(trim($this->search) !== '', fn ($query) => $query->where('name', 'like', '%'.trim($this->search).'%'))
            ->with(['type', 'grants'])->withCount(['grants', 'dataSources'])
            ->orderBy('name')
            ->paginate(15);
    }

    #[\Livewire\Attributes\Computed]
    public function types()
    {
        return SourceOwnerType::query()->where('is_active', true)->orderBy('name')->get();
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', \App\Models\SourceOwner::class);

        return $this->view();
    }
}
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Source registry'], ['label' => 'Providers']]" />
        <x-layout.page-header eyebrow="System" title="Providers" description="Organizations responsible for source systems, with their classification and authorization activity.">
        <x-slot name="actions"><x-ui.button href="{{ route('administration.data-providers', ['modal' => 'create']) }}"><x-ui.icon name="plus" size="4" /> Add provider</x-ui.button></x-slot>
    </x-layout.page-header>

    @if (request()->query('created'))<x-ui.alert variant="success" title="Provider registered">The provider is now available when creating an authorization grant.</x-ui.alert>@endif

    <div class="max-w-md"><x-data.search-input id="provider-search" wire:model.live.debounce.300ms="search" placeholder="Provider name" /></div>
    <x-ui.panel title="Provider register" description="The organizations that own source data.">
        @if ($this->owners->isEmpty())
            <x-ui.empty-state title="No providers" description="Register a provider before creating a source authorization grant." icon="governance" />
        @else
            <x-data.table class="hidden md:block"><table class="min-w-full divide-y divide-border text-left"><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Provider</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Type</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Contact</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Source systems</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Grants</th><th class="px-5 py-3 text-right"><span class="sr-only">Actions</span></th></tr></thead><tbody class="divide-y divide-border">@foreach ($this->owners as $owner)<tr wire:key="provider-{{ $owner->id }}"><td class="px-5 py-4 text-sm font-semibold text-foreground">{{ $owner->name }}</td><td class="px-5 py-4 text-sm text-muted">{{ $owner->type?->name ?? 'Unclassified' }}</td><td class="px-5 py-4 text-sm text-muted">{{ $owner->contact ?? 'Not recorded' }}</td><td class="px-5 py-4 text-sm text-muted">{{ $owner->data_sources_count }}</td><td class="px-5 py-4 text-sm text-muted">{{ $owner->grants_count }}</td><td class="whitespace-nowrap px-5 py-4 text-right"><x-ui.button type="button" size="compact" variant="secondary" wire:click="openEdit({{ $owner->id }})">Edit</x-ui.button></td></tr>@endforeach</tbody></table></x-data.table>
            <div class="divide-y divide-border md:hidden">@foreach ($this->owners as $owner)<article wire:key="mobile-provider-{{ $owner->id }}" class="space-y-2 p-5"><div class="flex items-start justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">{{ $owner->name }}</h2><p class="mt-1 text-xs text-muted">{{ $owner->type?->name ?? 'Unclassified' }}</p></div><x-ui.badge variant="info">{{ $owner->grants_count }} grants</x-ui.badge></div><p class="text-sm text-muted">{{ $owner->contact ?? 'Contact not recorded' }}</p><x-ui.button type="button" size="sm" variant="secondary" wire:click="openEdit({{ $owner->id }})">Edit provider</x-ui.button></article>@endforeach</div>
        @endif
        @if ($this->owners->hasPages())<div class="border-t border-border px-5 py-4"><x-ui.pagination :paginator="$this->owners" /></div>@endif
    </x-ui.panel>

    @if (in_array($modal, ['create', 'edit'], true))
        <x-ui.modal :title="$modal === 'edit' ? 'Edit provider' : 'Register provider'" description="Record the organization responsible for one or more source systems and its supporting references." :close-url="route('administration.data-providers')">
            <form wire:submit="{{ $modal === 'edit' ? 'updateOwner' : 'createOwner' }}" class="space-y-4">
                <x-ui.validation-summary title="Provider requires attention" />
                <x-ui.select id="owner-type" label="Provider type" wire:model="ownerTypeId" required><option value="">Select provider type</option>@foreach ($this->types as $type)<option value="{{ $type->id }}">{{ $type->name }}</option>@endforeach</x-ui.select>
                <x-ui.input id="owner-name" label="Provider name" wire:model="ownerName" required />
                <x-ui.input id="owner-contact" label="Contact details" hint="A contact person, team, email address, phone number, or other route for provider enquiries." wire:model="ownerContact" />
                <x-ui.input id="owner-provenance" label="Provenance URI" hint="Official website or registry URL of the provider." type="url" wire:model="ownerProvenanceUri" />
                <x-ui.input id="owner-evidence" label="Supporting evidence reference" hint="A document title, agreement number, or internal evidence record supporting this provider." wire:model="ownerEvidenceReference" />
                <div class="flex justify-end gap-2"><x-ui.button :href="route('administration.data-providers')" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit">{{ $modal === 'edit' ? 'Save changes' : 'Register provider' }}</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
