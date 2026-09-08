<?php

use App\Enums\DomainConceptDomain;
use App\Models\DomainConcept;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'domain', except: 'all')]
    public string $domainFilter = 'all';

    public ?string $modal = null;

    public ?int $conceptId = null;

    public string $domain = '';

    public string $code = '';

    public string $name = '';

    public string $description = '';

    public bool $isActive = true;

    public function mount(): void
    {
        $this->modal = request()->query('modal');
        if ($this->modal === 'edit' && ($conceptId = request()->integer('concept'))) {
            $this->loadConcept($conceptId);
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedDomainFilter(): void
    {
        $this->resetPage();
    }

    public function openEdit(int $conceptId): void
    {
        $this->redirectRoute('administration.domain-concepts', ['modal' => 'edit', 'concept' => $conceptId]);
    }

    public function generateCode(): void
    {
        if ($this->conceptId !== null || $this->name === '') {
            return;
        }

        $this->code = str($this->name)->trim()->snake()->toString();
    }

    public function updatedName(): void
    {
        $this->generateCode();
    }

    public function saveConcept(): void
    {
        $concept = $this->conceptId === null ? null : DomainConcept::query()->findOrFail($this->conceptId);
        $this->authorize($concept === null ? 'create' : 'update', $concept ?? DomainConcept::class);
        $validated = Validator::make([
            'domain' => $this->domain,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'is_active' => $this->isActive,
        ], [
            'domain' => ['required', Rule::enum(DomainConceptDomain::class)],
            'code' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:_[a-z0-9]+)*$/', Rule::unique('domain_concepts', 'code')->ignore($concept?->id)->where('country_code', config('health_financing.instance.country_code'))],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['boolean'],
        ])->validate();

        if ($concept === null) {
            DomainConcept::query()->create([...$validated, 'country_code' => config('health_financing.instance.country_code')]);
        } else {
            $concept->update(collect($validated)->except('code')->all());
        }

        $this->redirectRoute('administration.domain-concepts', ['saved' => '1']);
    }

    public function archiveConcept(int $conceptId): void
    {
        $concept = DomainConcept::query()->findOrFail($conceptId);
        $this->authorize('update', $concept);
        $concept->update(['is_active' => false]);
        $this->redirectRoute('administration.domain-concepts', ['archived' => '1']);
    }

    public function reactivateConcept(int $conceptId): void
    {
        $concept = DomainConcept::query()->findOrFail($conceptId);
        $this->authorize('update', $concept);
        $concept->update(['is_active' => true]);
        $this->redirectRoute('administration.domain-concepts', ['reactivated' => '1']);
    }

    #[Computed]
    public function concepts()
    {
        return DomainConcept::query()
            ->when($this->domainFilter !== 'all', fn ($query) => $query->where('domain', $this->domainFilter))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(fn ($query) => $query->where('name', 'like', $search)->orWhere('code', 'like', $search));
            })
            ->orderBy('domain')->orderBy('name')->paginate(20);
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', DomainConcept::class);
        return $this->view();
    }

    private function loadConcept(int $conceptId): void
    {
        $concept = DomainConcept::query()->findOrFail($conceptId);
        $this->conceptId = $concept->id;
        $this->domain = $concept->domain->value;
        $this->code = $concept->code;
        $this->name = $concept->name;
        $this->description = $concept->description ?? '';
        $this->isActive = $concept->is_active;
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Reference catalogues'], ['label' => 'Domain concepts']]" />
    <x-layout.page-header eyebrow="System" title="Domain concepts" description="Maintain the controlled health-financing concepts available for source authorization.">
        <x-slot name="actions"><x-ui.button :href="route('administration.domain-concepts', ['modal' => 'create'])"><x-ui.icon name="plus" size="4" /> Add domain concept</x-ui.button></x-slot>
    </x-layout.page-header>
    @if (request()->query('saved'))<x-ui.alert variant="success" title="Domain concept saved">The domain concept catalogue has been updated.</x-ui.alert>@endif
    @if (request()->query('archived'))<x-ui.alert variant="info" title="Domain concept archived">It remains available in historical grant scopes but cannot be selected for new grants.</x-ui.alert>@endif
    @if (request()->query('reactivated'))<x-ui.alert variant="success" title="Domain concept reactivated">It is available for new grants again.</x-ui.alert>@endif
    <div class="grid gap-4 md:grid-cols-[minmax(0,1fr)_16rem]"><x-data.search-input id="domain-concept-search" wire:model.live.debounce.300ms="search" placeholder="Search name or code" /><x-ui.select id="domain-filter" aria-label="Filter by domain" wire:model.live="domainFilter"><option value="all">All domains</option>@foreach (DomainConceptDomain::cases() as $domainOption)<option value="{{ $domainOption->value }}">{{ str($domainOption->value)->replace('_', ' ')->headline() }}</option>@endforeach</x-ui.select></div>
    <x-ui.panel title="Domain concept catalogue" description="Stable codes are used in authorization scope; labels and descriptions provide human context.">
        @if ($this->concepts->isEmpty())<x-ui.empty-state title="No domain concepts match these filters" description="Broaden the search or add a domain concept." icon="sources" />@else
            <x-data.table class="hidden md:block"><table class="min-w-full divide-y divide-border text-left"><caption class="sr-only">Domain concepts</caption><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Concept</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Code</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead><tbody class="divide-y divide-border">@foreach ($this->concepts as $concept)<tr wire:key="domain-concept-{{ $concept->id }}"><td class="px-5 py-4"><p class="text-sm font-semibold text-foreground">{{ $concept->name }}</p><p class="mt-1 text-xs text-muted">{{ str($concept->domain->value)->replace('_', ' ')->headline() }}</p></td><td class="px-5 py-4 font-mono text-xs text-muted">{{ $concept->code }}</td><td class="px-5 py-4"><x-ui.badge :variant="$concept->is_active ? 'success' : 'neutral'">{{ $concept->is_active ? 'Active' : 'Archived' }}</x-ui.badge></td><td class="whitespace-nowrap px-5 py-4 text-right"><div class="inline-flex items-center justify-end gap-2"><x-ui.button size="compact" variant="secondary" type="button" wire:click="openEdit({{ $concept->id }})">Edit</x-ui.button><x-ui.action-menu label="More actions for {{ $concept->name }}">@if ($concept->is_active)<button type="button" role="menuitem" wire:click="archiveConcept({{ $concept->id }})" wire:confirm="Archive this domain concept? It will no longer be available for new grants." class="block w-full rounded px-3 py-2 text-left text-sm text-danger hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Archive</button>@else<button type="button" role="menuitem" wire:click="reactivateConcept({{ $concept->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Reactivate</button>@endif</x-ui.action-menu></div></td></tr>@endforeach</tbody></table></x-data.table>
            <div class="divide-y divide-border md:hidden">@foreach ($this->concepts as $concept)<article wire:key="mobile-domain-concept-{{ $concept->id }}" class="space-y-3 p-5"><div class="flex items-start justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">{{ $concept->name }}<span class="mt-1 block text-xs font-normal text-muted">{{ str($concept->domain->value)->replace('_', ' ')->headline() }}</span></h2></div><x-ui.badge :variant="$concept->is_active ? 'success' : 'neutral'">{{ $concept->is_active ? 'Active' : 'Archived' }}</x-ui.badge></div><p class="font-mono text-xs text-muted">{{ $concept->code }}</p><div class="flex gap-2"><x-ui.button size="sm" variant="secondary" type="button" wire:click="openEdit({{ $concept->id }})">Edit</x-ui.button><x-ui.action-menu label="More actions for {{ $concept->name }}">@if ($concept->is_active)<button type="button" role="menuitem" wire:click="archiveConcept({{ $concept->id }})" wire:confirm="Archive this domain concept?" class="block w-full rounded px-3 py-2 text-left text-sm text-danger">Archive</button>@else<button type="button" role="menuitem" wire:click="reactivateConcept({{ $concept->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-foreground">Reactivate</button>@endif</x-ui.action-menu></div></article>@endforeach</div>
        @endif
        @if ($this->concepts->hasPages())<div class="border-t border-border px-5 py-4"><x-ui.pagination :paginator="$this->concepts" /></div>@endif
    </x-ui.panel>
    @if (in_array($modal, ['create', 'edit'], true))<x-ui.modal :title="$modal === 'edit' ? 'Edit domain concept' : 'New domain concept'" description="Use a stable code and a clear human-readable label." :close-url="route('administration.domain-concepts')"><form wire:submit="saveConcept" class="space-y-4"><x-ui.validation-summary title="Domain concept requires attention" /><x-ui.select id="concept-domain" label="Domain" wire:model="domain" required><option value="">Select a domain</option>@foreach (DomainConceptDomain::cases() as $domainOption)<option value="{{ $domainOption->value }}">{{ str($domainOption->value)->replace('_', ' ')->headline() }}</option>@endforeach</x-ui.select><x-ui.input id="concept-name" label="Name" wire:model.live.blur="name" required /><x-ui.input id="concept-code" label="Stable code" hint="Codes cannot be changed after creation." wire:model="code" :readonly="$modal === 'edit'" required /><x-ui.textarea id="concept-description" label="Description" wire:model="description" /><x-ui.checkbox label="Available for new grants" wire:model="isActive" /><div class="flex justify-end gap-2"><x-ui.button :href="route('administration.domain-concepts')" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit">Save domain concept</x-ui.button></div></form></x-ui.modal>@endif
</div>
