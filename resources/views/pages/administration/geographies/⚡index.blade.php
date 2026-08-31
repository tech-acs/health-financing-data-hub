<?php

use App\Enums\GeographyLevel;
use App\Models\Geography;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')] public string $search = '';
    #[Url(as: 'level', except: 'all')] public string $levelFilter = 'all';
    public ?string $modal = null;
    public ?int $geographyId = null;
    public string $code = '';
    public string $name = '';
    public string $level = '';
    public string $parentId = '';
    public bool $isActive = true;

    public function mount(): void
    {
        $this->modal = request()->query('modal');
        if ($this->modal === 'edit' && ($id = request()->integer('geography'))) {
            $geography = Geography::query()->findOrFail($id);
            $this->geographyId = $geography->id;
            $this->code = $geography->code;
            $this->name = $geography->name;
            $this->level = $geography->level->value;
            $this->parentId = (string) ($geography->parent_id ?? '');
            $this->isActive = $geography->is_active;
        }
    }

    public function updatedSearch(): void { $this->resetPage(); }
    public function updatedLevelFilter(): void { $this->resetPage(); }
    public function openEdit(int $id): void { $this->redirectRoute('administration.geographies', ['modal' => 'edit', 'geography' => $id]); }
    public function updatedName(): void
    {
        if ($this->geographyId === null && $this->name !== '') { $this->code = str($this->name)->trim()->snake()->toString(); }
    }

    public function saveGeography(): void
    {
        $geography = $this->geographyId === null ? null : Geography::query()->findOrFail($this->geographyId);
        $this->authorize($geography === null ? 'create' : 'update', $geography ?? Geography::class);
        $validated = Validator::make([
            'code' => $this->code, 'name' => $this->name, 'level' => $this->level,
            'parent_id' => $this->parentId ?: null, 'is_active' => $this->isActive,
        ], [
            'code' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:_[a-z0-9]+)*$/', Rule::unique('geographies', 'code')->ignore($geography?->id)->where('country_code', config('health_financing.instance.country_code'))],
            'name' => ['required', 'string', 'max:255'], 'level' => ['required', Rule::enum(GeographyLevel::class)],
            'parent_id' => ['nullable', 'integer', Rule::exists('geographies', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'is_active' => ['boolean'],
        ])->validate();
        if ($validated['parent_id'] !== null) {
            $parent = Geography::query()->findOrFail($validated['parent_id']);
            if (! $parent->is_active || $parent->level->rank() >= GeographyLevel::from($validated['level'])->rank()) {
                throw ValidationException::withMessages(['parent_id' => 'The parent must be active and at a higher geography level.']);
            }
        }
        if ($geography === null) { Geography::query()->create([...$validated, 'country_code' => config('health_financing.instance.country_code')]); }
        else { $geography->update(collect($validated)->except('code')->all()); }
        $this->redirectRoute('administration.geographies', ['saved' => '1']);
    }

    public function archiveGeography(int $id): void
    {
        $geography = Geography::query()->findOrFail($id);
        $this->authorize('update', $geography);
        if ($geography->children()->where('is_active', true)->exists()) { $this->addError('archive', 'Archive active child geographies first.'); return; }
        $geography->update(['is_active' => false]);
        $this->redirectRoute('administration.geographies', ['archived' => '1']);
    }

    public function reactivateGeography(int $id): void
    {
        $geography = Geography::query()->findOrFail($id);
        $this->authorize('update', $geography);
        if ($geography->parent_id !== null && ! $geography->parent()->where('is_active', true)->exists()) { $this->addError('archive', 'Reactivate the parent geography first.'); return; }
        $geography->update(['is_active' => true]);
        $this->redirectRoute('administration.geographies', ['reactivated' => '1']);
    }

    #[Computed] public function geographies()
    {
        return Geography::query()->with('parent')->when($this->levelFilter !== 'all', fn ($query) => $query->where('level', $this->levelFilter))->when(trim($this->search) !== '', function ($query): void { $search = '%'.trim($this->search).'%'; $query->where(fn ($query) => $query->where('name', 'like', $search)->orWhere('code', 'like', $search)); })->orderBy('level')->orderBy('name')->paginate(20);
    }

    #[Computed] public function parents()
    {
        return Geography::query()->where('is_active', true)->orderBy('level')->orderBy('name')->get();
    }

    public function render(): mixed { $this->authorize('viewAny', Geography::class); return $this->view(); }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Ingestion controls'], ['label' => 'Geographies']]" />
    <x-layout.page-header eyebrow="System" title="Geographies" description="Maintain the places available for source authorization and data ingestion."><x-slot name="actions"><x-ui.button :href="route('administration.geographies', ['modal' => 'create'])"><x-ui.icon name="plus" size="4" /> Add geography</x-ui.button></x-slot></x-layout.page-header>
    @if (request()->query('saved'))<x-ui.alert variant="success" title="Geography saved">The geography catalogue has been updated.</x-ui.alert>@endif
    @if (request()->query('archived'))<x-ui.alert variant="info" title="Geography archived">It is no longer available for new grants.</x-ui.alert>@endif
    @if (request()->query('reactivated'))<x-ui.alert variant="success" title="Geography reactivated">It is available for new grants again.</x-ui.alert>@endif
    <div class="grid gap-4 md:grid-cols-[minmax(0,1fr)_16rem]"><x-data.search-input id="geography-search" wire:model.live.debounce.300ms="search" placeholder="Search name or code" /><x-ui.select id="geography-level-filter" aria-label="Filter by level" wire:model.live="levelFilter"><option value="all">All levels</option>@foreach (GeographyLevel::cases() as $option)<option value="{{ $option->value }}">{{ str($option->value)->lower()->headline() }}</option>@endforeach</x-ui.select></div>
    <x-ui.panel title="Geography catalogue" description="Stable codes identify actual places. Parent relationships must follow the geography hierarchy.">
        @if ($this->geographies->isEmpty())<x-ui.empty-state title="No geographies match these filters" description="Broaden the search or add a geography." icon="sources" />@else
            <x-data.table class="hidden md:block"><table class="min-w-full divide-y divide-border text-left"><caption class="sr-only">Geographies</caption><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Place</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Level</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Parent</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead><tbody class="divide-y divide-border">@foreach ($this->geographies as $geography)<tr wire:key="geography-{{ $geography->id }}"><td class="px-5 py-4"><p class="text-sm font-semibold text-foreground">{{ $geography->name }}</p><p class="mt-1 font-mono text-xs text-muted">{{ $geography->code }}</p></td><td class="px-5 py-4 text-sm text-muted">{{ str($geography->level->value)->lower()->headline() }}</td><td class="px-5 py-4 text-sm text-muted">{{ $geography->parent?->name ?? 'None' }}</td><td class="px-5 py-4"><x-ui.badge :variant="$geography->is_active ? 'success' : 'neutral'">{{ $geography->is_active ? 'Active' : 'Archived' }}</x-ui.badge></td><td class="whitespace-nowrap px-5 py-4 text-right"><div class="flex items-center justify-end gap-2"><x-ui.button size="compact" variant="secondary" type="button" wire:click="$set('modal', 'edit')">Edit</x-ui.button><x-ui.action-menu label="More actions for {{ $geography->name }}">@if ($geography->is_active)<button type="button" role="menuitem" wire:click="archiveGeography({{ $geography->id }})" wire:confirm="Archive this geography?" class="block w-full rounded px-3 py-2 text-left text-sm text-danger">Archive</button>@else<button type="button" role="menuitem" wire:click="reactivateGeography({{ $geography->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-foreground">Reactivate</button>@endif</x-ui.action-menu></div></td></tr>@endforeach</tbody></table></x-data.table>
            <div class="divide-y divide-border md:hidden">@foreach ($this->geographies as $geography)<article wire:key="mobile-geography-{{ $geography->id }}" class="space-y-3 p-5"><div class="flex items-start justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">{{ $geography->name }}</h2><p class="mt-1 font-mono text-xs text-muted">{{ $geography->code }}</p></div><x-ui.badge :variant="$geography->is_active ? 'success' : 'neutral'">{{ $geography->is_active ? 'Active' : 'Archived' }}</x-ui.badge></div><p class="text-sm text-muted">{{ str($geography->level->value)->lower()->headline() }} · {{ $geography->parent?->name ?? 'No parent' }}</p><x-ui.action-menu label="More actions for {{ $geography->name }}">@if ($geography->is_active)<button type="button" role="menuitem" wire:click="archiveGeography({{ $geography->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-danger">Archive</button>@else<button type="button" role="menuitem" wire:click="reactivateGeography({{ $geography->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-foreground">Reactivate</button>@endif</x-ui.action-menu></article>@endforeach</div>
        @endif
        @if ($this->geographies->hasPages())<div class="border-t border-border px-5 py-4"><x-ui.pagination :paginator="$this->geographies" /></div>@endif
    </x-ui.panel>
    @if (in_array($modal, ['create', 'edit'], true))<x-ui.modal :title="$modal === 'edit' ? 'Edit geography' : 'New geography'" description="Use a stable code and identify the place's level and parent." :close-url="route('administration.geographies')"><form wire:submit="saveGeography" class="space-y-4"><x-ui.validation-summary title="Geography requires attention" /><x-ui.input id="geography-name" label="Name" wire:model.live.blur="name" required /><x-ui.input id="geography-code" label="Stable code" hint="Codes cannot be changed after creation." wire:model="code" :readonly="$modal === 'edit'" required /><x-ui.select id="geography-level" label="Level" wire:model="level" required><option value="">Select a level</option>@foreach (GeographyLevel::cases() as $option)<option value="{{ $option->value }}">{{ str($option->value)->lower()->headline() }}</option>@endforeach</x-ui.select><x-ui.select id="geography-parent" label="Parent geography" wire:model="parentId"><option value="">No parent</option>@foreach ($this->parents as $parent)<option value="{{ $parent->id }}">{{ $parent->name }} ({{ str($parent->level->value)->lower()->headline() }})</option>@endforeach</x-ui.select><x-ui.checkbox label="Available for new grants" wire:model="isActive" /><div class="flex justify-end gap-2"><x-ui.button :href="route('administration.geographies')" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit">Save geography</x-ui.button></div></form></x-ui.modal>@endif
</div>
