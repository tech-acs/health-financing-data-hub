<?php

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

    public ?int $typeId = null;

    public string $code = '';

    public string $name = '';

    public string $description = '';

    public int $sortOrder = 0;

    public bool $isActive = true;

    public function mount(): void
    {
        $this->modal = request()->query('modal');

        if ($this->modal === 'edit' && ($typeId = request()->integer('type'))) {
            $this->loadType($typeId);
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function openCreate(): void
    {
        $this->redirectRoute('administration.data-provider-types', ['modal' => 'create']);
    }

    public function openEdit(int $typeId): void
    {
        $this->redirectRoute('administration.data-provider-types', ['modal' => 'edit', 'type' => $typeId]);
    }

    public function saveType(): void
    {
        $type = $this->typeId === null ? null : SourceOwnerType::query()
            ->whereKey($this->typeId)
            ->firstOrFail();

        $this->authorize($type === null ? 'create' : 'update', $type ?? SourceOwnerType::class);

        $validated = Validator::make([
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'sort_order' => $this->sortOrder,
            'is_active' => $this->isActive,
        ], [
            'code' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:_[a-z0-9]+)*$/', Rule::unique('source_owner_types', 'code')->ignore($type?->id)],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['boolean'],
        ])->validate();

        if ($type === null) {
            SourceOwnerType::query()->create($validated);
        } else {
            $type->update($validated);
        }

        $this->redirectRoute('administration.data-provider-types', ['saved' => '1']);
    }

    public function archiveType(int $typeId): void
    {
        $type = SourceOwnerType::query()->findOrFail($typeId);
        $this->authorize('update', $type);
        $type->update(['is_active' => false]);

        $this->redirectRoute('administration.data-provider-types', ['archived' => '1']);
    }

    #[\Livewire\Attributes\Computed]
    public function types()
    {
        return SourceOwnerType::query()
            ->withCount('owners')
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('code', 'like', $search)
                        ->orWhere('name', 'like', $search)
                        ->orWhere('description', 'like', $search);
                });
            })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->paginate(15);
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', SourceOwnerType::class);

        return $this->view();
    }

    private function loadType(int $typeId): void
    {
        $type = SourceOwnerType::query()->findOrFail($typeId);
        $this->typeId = $type->id;
        $this->code = $type->code;
        $this->name = $type->name;
        $this->description = $type->description ?? '';
        $this->sortOrder = $type->sort_order;
        $this->isActive = $type->is_active;
    }
}
?>

<div class="space-y-6">
        <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Source registry'], ['label' => 'Data provider types']]" />
        <x-layout.page-header eyebrow="System" title="Data provider types" description="Maintain the controlled categories used to classify source providers.">
        <x-slot name="actions"><x-ui.button :href="route('administration.data-provider-types', ['modal' => 'create'])"><x-ui.icon name="plus" size="4" /> Add provider type</x-ui.button></x-slot>
    </x-layout.page-header>

    @if (request()->query('saved'))<x-ui.alert variant="success" title="Provider type saved">The provider type register has been updated.</x-ui.alert>@endif
    @if (request()->query('archived'))<x-ui.alert variant="info" title="Provider type archived">The type remains visible for historical providers but is no longer available for new providers.</x-ui.alert>@endif

    <div class="max-w-md"><x-data.search-input id="provider-type-search" wire:model.live.debounce.300ms="search" placeholder="Code, name, or description" /></div>
    <x-ui.panel title="Provider type register" description="Controlled categories used to classify providers.">
        @if ($this->types->isEmpty())
            <x-ui.empty-state title="No provider types" description="Create a provider type before registering data providers." icon="governance" />
        @else
            <x-data.table class="hidden md:block"><table class="min-w-full divide-y divide-border text-left"><caption class="sr-only">Data provider types</caption><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Type</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Description</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Providers</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead><tbody class="divide-y divide-border">@foreach ($this->types as $type)<tr wire:key="provider-type-{{ $type->id }}"><td class="px-5 py-4"><p class="text-sm font-semibold text-foreground">{{ $type->name }}</p><p class="mt-1 text-xs text-muted">{{ $type->code }}</p></td><td class="px-5 py-4 text-sm text-muted">{{ $type->description ?? 'No description' }}</td><td class="px-5 py-4"><x-ui.badge :variant="$type->is_active ? 'success' : 'neutral'">{{ $type->is_active ? 'Active' : 'Archived' }}</x-ui.badge></td><td class="px-5 py-4 text-sm text-muted">{{ $type->owners_count }}</td><td class="whitespace-nowrap px-5 py-4 text-right"><div class="inline-flex items-center justify-end gap-2"><x-ui.button size="compact" variant="secondary" type="button" wire:click="openEdit({{ $type->id }})">Edit</x-ui.button>@if ($type->is_active)<x-ui.action-menu label="More actions for {{ $type->name }}"><button type="button" role="menuitem" wire:click="archiveType({{ $type->id }})" wire:confirm="Archive this provider type? It will no longer be available for new providers." class="block w-full rounded px-3 py-2 text-left text-sm text-danger hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Archive</button></x-ui.action-menu>@endif</div></td></tr>@endforeach</tbody></table></x-data.table>
            <div class="divide-y divide-border md:hidden">@foreach ($this->types as $type)<article wire:key="mobile-provider-type-{{ $type->id }}" class="space-y-3 p-5"><div class="flex items-start justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">{{ $type->name }}</h2><p class="mt-1 text-xs text-muted">{{ $type->code }}</p></div><x-ui.badge :variant="$type->is_active ? 'success' : 'neutral'">{{ $type->is_active ? 'Active' : 'Archived' }}</x-ui.badge></div><p class="text-sm text-muted">{{ $type->description ?? 'No description' }}</p><p class="text-xs text-muted">{{ $type->owners_count }} provider(s)</p><div class="flex flex-wrap gap-2"><x-ui.button size="sm" variant="secondary" type="button" wire:click="openEdit({{ $type->id }})">Edit</x-ui.button>@if ($type->is_active)<x-ui.button size="sm" variant="danger" type="button" wire:click="archiveType({{ $type->id }})" wire:confirm="Archive this provider type? It will no longer be available for new providers.">Archive</x-ui.button>@endif</div></article>@endforeach</div>
        @endif
        @if ($this->types->hasPages())<div class="border-t border-border px-5 py-4"><x-ui.pagination :paginator="$this->types" /></div>@endif
    </x-ui.panel>

    @if (in_array($modal, ['create', 'edit'], true))
        <x-ui.modal :title="$modal === 'edit' ? 'Edit provider type' : 'New provider type'" description="Use a stable code for integrations and a clear name for staff." :close-url="route('administration.data-provider-types')">
            <form wire:submit="saveType" class="space-y-4">
                <x-ui.input id="provider-type-code" label="Code" hint="Use lowercase snake_case; codes are stable identifiers." wire:model="code" required />
                <x-ui.input id="provider-type-name" label="Name" wire:model="name" required />
                <x-ui.textarea id="provider-type-description" label="Description" wire:model="description" />
                <x-ui.input id="provider-type-sort-order" label="Display order" type="number" wire:model="sortOrder" required />
                <x-ui.checkbox label="Available for new data providers" wire:model="isActive" />
                <div class="flex justify-end gap-2"><x-ui.button :href="route('administration.data-provider-types')" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit">Save provider type</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
