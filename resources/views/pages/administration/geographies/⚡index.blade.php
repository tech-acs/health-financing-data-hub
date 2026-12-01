<?php

use App\Enums\GeographyImportStatus;
use App\Enums\GeographyLevel;
use App\Jobs\ImportGeographies;
use App\Models\CanonicalShaFact;
use App\Models\DerivedIndicator;
use App\Models\Geography;
use App\Models\GeographyImport;
use App\Models\ReleasePackageItem;
use App\Models\ShaAccount;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceAuthorizationWithdrawal;
use App\Models\SourceDecision;
use App\Models\SourceRow;
use App\Models\SourceSubmission;
use App\Services\GeographyImportService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new class extends Component
{
    use WithFileUploads;
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'level', except: 'all')]
    public string $levelFilter = 'all';

    public ?string $modal = null;

    public ?int $geographyId = null;

    public string $code = '';

    public string $name = '';

    public string $level = '';

    public string $parentId = '';

    public bool $isActive = true;

    public string $deleteConfirmation = '';

    public mixed $importFile = null;

    /** @var list<string> */
    public array $importHeaders = [];

    /** @var array<string, array{code: string, name: string}> */
    public array $importMapping = [];

    public string $importStep = 'upload';

    private GeographyImportService $importService;

    public function boot(GeographyImportService $importService): void
    {
        $this->importService = $importService;
    }

    public function mount(): void
    {
        $this->modal = request()->query('modal');
        $this->importMapping = $this->emptyImportMapping();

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

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedLevelFilter(): void
    {
        $this->resetPage();
    }

    public function openEdit(int $id): void
    {
        $this->redirectRoute('administration.geographies', ['modal' => 'edit', 'geography' => $id]);
    }

    public function updatedName(): void
    {
        if ($this->geographyId === null && $this->name !== '') {
            $this->code = str($this->name)->trim()->snake()->toString();
        }
    }

    public function saveGeography(): void
    {
        $geography = $this->geographyId === null ? null : Geography::query()->findOrFail($this->geographyId);
        $this->authorize($geography === null ? 'create' : 'update', $geography ?? Geography::class);
        $validated = Validator::make([
            'code' => $this->code,
            'name' => $this->name,
            'level' => $this->level,
            'parent_id' => $this->parentId ?: null,
            'is_active' => $this->isActive,
        ], [
            'code' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:_[a-z0-9]+)*$/', Rule::unique('geographies', 'code')->ignore($geography?->id)->where('country_code', config('health_financing.instance.country_code'))],
            'name' => ['required', 'string', 'max:255'],
            'level' => ['required', Rule::enum(GeographyLevel::class)],
            'parent_id' => ['nullable', 'integer', Rule::exists('geographies', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'is_active' => ['boolean'],
        ])->validate();

        if ($validated['parent_id'] !== null) {
            $parent = Geography::query()->findOrFail($validated['parent_id']);
            if (! $parent->is_active || $parent->level->rank() >= GeographyLevel::from($validated['level'])->rank()) {
                throw ValidationException::withMessages(['parent_id' => 'The parent must be active and at a higher geography level.']);
            }
        }

        if ($geography === null) {
            Geography::query()->create([...$validated, 'country_code' => config('health_financing.instance.country_code')]);
        } else {
            $geography->update(collect($validated)->except('code')->all());
        }

        $this->redirectRoute('administration.geographies', ['saved' => '1']);
    }

    public function prepareGeographyImport(): void
    {
        $this->authorize('create', Geography::class);
        $this->assertNationalGeographyExists();
        $this->validateImportFile();

        $this->importHeaders = $this->importService->headers(
            $this->importFile->getRealPath(),
            $this->importFile->getClientOriginalExtension(),
        );
        $this->importMapping = $this->importService->suggestedMapping($this->importHeaders);
        $this->importStep = 'mapping';
        $this->resetValidation();
    }

    public function returnToImportUpload(): void
    {
        $this->importStep = 'upload';
        $this->resetValidation();
    }

    public function queueGeographyImport(): void
    {
        $this->authorize('create', Geography::class);
        $this->assertNationalGeographyExists();
        $this->validateImportFile();
        $mapping = $this->importService->validateMapping($this->importHeaders, $this->importMapping);
        $disk = (string) config('filesystems.default');
        $path = $this->importFile->store('geography-imports', $disk);

        if (! is_string($path)) {
            throw ValidationException::withMessages(['importFile' => 'The geography spreadsheet could not be stored.']);
        }

        $import = GeographyImport::query()->create([
            'country_code' => config('health_financing.instance.country_code'),
            'submitted_by_user_id' => Auth::id(),
            'storage_disk' => $disk,
            'file_path' => $path,
            'original_filename' => $this->importFile->getClientOriginalName(),
            'column_mapping' => $mapping,
            'status' => GeographyImportStatus::Queued,
        ]);

        ImportGeographies::dispatch($import->id);

        $this->reset('importFile', 'importHeaders');
        $this->importMapping = $this->emptyImportMapping();
        $this->importStep = 'upload';
        $this->redirectRoute('administration.geographies', ['import_queued' => '1']);
    }

    public function archiveGeography(int $id): void
    {
        $geography = Geography::query()->findOrFail($id);
        $this->authorize('update', $geography);
        if ($geography->children()->where('is_active', true)->exists()) {
            $this->addError('archive', 'Archive active child geographies first.');

            return;
        }
        $geography->update(['is_active' => false]);
        $this->redirectRoute('administration.geographies', ['archived' => '1']);
    }

    public function reactivateGeography(int $id): void
    {
        $geography = Geography::query()->findOrFail($id);
        $this->authorize('update', $geography);
        if ($geography->parent_id !== null && ! $geography->parent()->where('is_active', true)->exists()) {
            $this->addError('archive', 'Reactivate the parent geography first.');

            return;
        }
        $geography->update(['is_active' => true]);
        $this->redirectRoute('administration.geographies', ['reactivated' => '1']);
    }

    public function deleteAllSubnationalGeographies(): void
    {
        $this->authorize('deleteAny', Geography::class);
        if ($this->deleteConfirmation !== 'DELETE') {
            throw ValidationException::withMessages(['deleteConfirmation' => 'Type DELETE to confirm this action.']);
        }

        try {
            DB::transaction(function (): void {
                if (GeographyImport::query()->whereIn('status', [GeographyImportStatus::Queued->value, GeographyImportStatus::Processing->value])->exists()) {
                    throw ValidationException::withMessages(['deleteConfirmation' => 'Wait for the current geography import to finish before deleting.']);
                }

                $subnational = fn () => Geography::query()->select('code')->where('level', '!=', GeographyLevel::National->value);
                foreach ([
                    SourceSubmission::class, SourceRow::class, CanonicalShaFact::class,
                    SourceDecision::class, ShaAccount::class, DerivedIndicator::class,
                    SourceAuthorizationWithdrawal::class, ReleasePackageItem::class,
                ] as $model) {
                    if ($model::query()->whereIn('geography', $subnational())->exists()) {
                        throw ValidationException::withMessages(['deleteConfirmation' => 'Some geographies are referenced by existing data and cannot be deleted.']);
                    }
                }

                if (DerivedIndicator::query()->whereIn('geography_id', Geography::query()->select('id')->where('level', '!=', GeographyLevel::National->value))->exists()
                    || SourceAuthorizationGrant::query()->where('source_wide', false)->whereJsonLength('geographies', '>', 0)->exists()) {
                    throw ValidationException::withMessages(['deleteConfirmation' => 'Some geographies are referenced by existing data or grants and cannot be deleted.']);
                }

                foreach ([GeographyLevel::Kebele, GeographyLevel::Woreda, GeographyLevel::Zone, GeographyLevel::Region] as $level) {
                    Geography::query()->where('level', $level->value)->delete();
                }
            });
        } catch (QueryException $exception) {
            if (! str_contains(strtolower($exception->getMessage()), 'foreign key')) {
                throw $exception;
            }

            throw ValidationException::withMessages(['deleteConfirmation' => 'Some geographies are still referenced and cannot be deleted.']);
        }

        $this->redirectRoute('administration.geographies', ['deleted' => '1']);
    }

    #[Computed]
    public function geographies(): mixed
    {
        return Geography::query()
            ->with('parent')
            ->when($this->levelFilter !== 'all', fn ($query) => $query->where('level', $this->levelFilter))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(fn ($query) => $query->where('name', 'like', $search)->orWhere('code', 'like', $search));
            })
            ->orderBy('level')
            ->orderBy('name')
            ->paginate(20);
    }

    #[Computed]
    public function parents(): mixed
    {
        return Geography::query()->where('is_active', true)->orderBy('level')->orderBy('name')->get();
    }

    #[Computed]
    public function nationalGeographyExists(): bool
    {
        return Geography::query()
            ->where('level', GeographyLevel::National->value)
            ->where('is_active', true)
            ->exists();
    }

    #[Computed]
    public function subnationalGeographyCount(): int
    {
        return Geography::query()->where('level', '!=', GeographyLevel::National->value)->count();
    }

    #[Computed]
    public function geographyImports(): mixed
    {
        return GeographyImport::query()->with('submitter')->latest()->limit(10)->get();
    }

    #[Computed]
    public function hasPendingImports(): bool
    {
        return GeographyImport::query()->whereIn('status', [
            GeographyImportStatus::Queued->value,
            GeographyImportStatus::Processing->value,
        ])->exists();
    }

    #[Computed]
    public function importableLevels(): array
    {
        return $this->importService->importableLevels();
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', Geography::class);

        return $this->view();
    }

    private function assertNationalGeographyExists(): void
    {
        if (! $this->nationalGeographyExists) {
            throw ValidationException::withMessages(['importFile' => 'Create and activate the national geography before importing subnational geographies.']);
        }
    }

    private function validateImportFile(): void
    {
        Validator::make(['importFile' => $this->importFile], [
            'importFile' => ['required', File::types(['csv', 'xlsx'])->max('12mb')],
        ], attributes: ['importFile' => 'geography spreadsheet'])->validate();
    }

    /** @return array<string, array{code: string, name: string}> */
    private function emptyImportMapping(): array
    {
        return collect($this->importService->importableLevels())
            ->mapWithKeys(fn (GeographyLevel $level): array => [$level->value => ['code' => '', 'name' => '']])
            ->all();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Reference catalogues'], ['label' => 'Geographies']]" />

    <x-layout.page-header eyebrow="System" title="Geographies" description="Maintain the places available for source authorization and data ingestion.">
        <x-slot name="actions">
            <div class="flex flex-wrap justify-end gap-2">
                @can('deleteAny', Geography::class)
                    @if ($this->subnationalGeographyCount > 0)
                        <x-ui.button :href="route('administration.geographies', ['modal' => 'delete-all'])" variant="danger">Delete all subnational</x-ui.button>
                    @endif
                @endcan
                @if ($this->nationalGeographyExists)
                    <x-ui.button :href="route('administration.geographies', ['modal' => 'import'])" variant="secondary">
                        <x-ui.icon name="upload" size="4" /> Import geographies
                    </x-ui.button>
                @endif
                <x-ui.button :href="route('administration.geographies', ['modal' => 'create'])">
                    <x-ui.icon name="plus" size="4" /> Add geography
                </x-ui.button>
            </div>
        </x-slot>
    </x-layout.page-header>

    @if (! $this->nationalGeographyExists)
        <x-ui.alert variant="warning" title="National geography required">Create and activate the national geography before importing subnational geographies.</x-ui.alert>
    @endif
    @if (request()->query('saved'))
        <x-ui.alert variant="success" title="Geography saved">The geography catalogue has been updated.</x-ui.alert>
    @endif
    @if (request()->query('archived'))
        <x-ui.alert variant="info" title="Geography archived">It is no longer available for new grants.</x-ui.alert>
    @endif
    @if (request()->query('reactivated'))
        <x-ui.alert variant="success" title="Geography reactivated">It is available for new grants again.</x-ui.alert>
    @endif
    @if (request()->query('import_queued'))
        <x-ui.alert variant="success" title="Import queued">The spreadsheet will be processed in the background. Valid rows will be imported and rejected rows will be reported below.</x-ui.alert>
    @endif
    @if (request()->query('deleted'))
        <x-ui.alert variant="success" title="Subnational geographies deleted">The national geography and import history were preserved.</x-ui.alert>
    @endif

    <div class="grid gap-4 md:grid-cols-[minmax(0,1fr)_16rem]">
        <x-data.search-input id="geography-search" wire:model.live.debounce.300ms="search" placeholder="Search name or code" />
        <x-ui.select id="geography-level-filter" aria-label="Filter by level" wire:model.live="levelFilter">
            <option value="all">All levels</option>
            @foreach (GeographyLevel::cases() as $option)
                <option value="{{ $option->value }}">{{ str($option->value)->lower()->headline() }}</option>
            @endforeach
        </x-ui.select>
    </div>

    <x-ui.panel title="Geography catalogue" description="Stable codes identify actual places. Parent relationships must follow the geography hierarchy.">
        @if ($this->geographies->isEmpty())
            <x-ui.empty-state title="No geographies match these filters" description="Broaden the search or add a geography." icon="sources" />
        @else
            <x-data.table class="hidden md:block">
                <table class="min-w-full divide-y divide-border text-left">
                    <caption class="sr-only">Geographies</caption>
                    <thead class="bg-surface-muted">
                        <tr>
                            <th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Place</th>
                            <th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Level</th>
                            <th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Parent</th>
                            <th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($this->geographies as $geography)
                            <tr wire:key="geography-{{ $geography->id }}">
                                <td class="px-5 py-4"><p class="text-sm font-semibold text-foreground">{{ $geography->name }}</p><p class="mt-1 font-mono text-xs text-muted">{{ $geography->code }}</p></td>
                                <td class="px-5 py-4 text-sm text-muted">{{ str($geography->level->value)->lower()->headline() }}</td>
                                <td class="px-5 py-4 text-sm text-muted">{{ $geography->parent?->name ?? 'None' }}</td>
                                <td class="px-5 py-4"><x-ui.badge :variant="$geography->is_active ? 'success' : 'neutral'">{{ $geography->is_active ? 'Active' : 'Archived' }}</x-ui.badge></td>
                                <td class="whitespace-nowrap px-5 py-4 text-right">
                                    <div class="flex items-center justify-end gap-2">
                                        <x-ui.button size="compact" variant="secondary" :href="route('administration.geographies', ['modal' => 'edit', 'geography' => $geography->id])">Edit</x-ui.button>
                                        <x-ui.action-menu label="More actions for {{ $geography->name }}">
                                            @if ($geography->is_active)
                                                <button type="button" role="menuitem" wire:click="archiveGeography({{ $geography->id }})" wire:confirm="Archive this geography?" class="block w-full rounded px-3 py-2 text-left text-sm text-danger">Archive</button>
                                            @else
                                                <button type="button" role="menuitem" wire:click="reactivateGeography({{ $geography->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-foreground">Reactivate</button>
                                            @endif
                                        </x-ui.action-menu>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-data.table>

            <div class="divide-y divide-border md:hidden">
                @foreach ($this->geographies as $geography)
                    <article wire:key="mobile-geography-{{ $geography->id }}" class="space-y-3 p-5">
                        <div class="flex items-start justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">{{ $geography->name }}</h2><p class="mt-1 font-mono text-xs text-muted">{{ $geography->code }}</p></div><x-ui.badge :variant="$geography->is_active ? 'success' : 'neutral'">{{ $geography->is_active ? 'Active' : 'Archived' }}</x-ui.badge></div>
                        <p class="text-sm text-muted">{{ str($geography->level->value)->lower()->headline() }} · {{ $geography->parent?->name ?? 'No parent' }}</p>
                        <x-ui.action-menu label="More actions for {{ $geography->name }}">
                            <a role="menuitem" href="{{ route('administration.geographies', ['modal' => 'edit', 'geography' => $geography->id]) }}" class="block w-full rounded px-3 py-2 text-left text-sm text-foreground">Edit</a>
                            @if ($geography->is_active)
                                <button type="button" role="menuitem" wire:click="archiveGeography({{ $geography->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-danger">Archive</button>
                            @else
                                <button type="button" role="menuitem" wire:click="reactivateGeography({{ $geography->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-foreground">Reactivate</button>
                            @endif
                        </x-ui.action-menu>
                    </article>
                @endforeach
            </div>
        @endif

        @if ($this->geographies->hasPages())
            <div class="border-t border-border px-5 py-4"><x-ui.pagination :paginator="$this->geographies" /></div>
        @endif
    </x-ui.panel>

    <div aria-live="polite" @if ($this->hasPendingImports) wire:poll.3s @endif>
        <x-ui.panel title="Recent imports" description="Spreadsheet imports preserve the national geography and report invalid rows without discarding valid rows.">
            @if ($this->geographyImports->isEmpty())
                <x-ui.empty-state title="No geography imports yet" description="Uploaded geography spreadsheets and their processing results will appear here." icon="sources" />
            @else
                <div class="divide-y divide-border">
                    @foreach ($this->geographyImports as $import)
                        @php
                            $badgeVariant = match ($import->status) {
                                GeographyImportStatus::Completed => 'success',
                                GeographyImportStatus::CompletedWithErrors => 'warning',
                                GeographyImportStatus::Failed => 'danger',
                                GeographyImportStatus::Processing => 'info',
                                default => 'neutral',
                            };
                        @endphp
                        <article wire:key="geography-import-{{ $import->id }}" class="py-4 first:pt-0 last:pb-0">
                            <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-start">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold text-foreground">{{ $import->original_filename }}</p>
                                    <p class="mt-1 text-xs text-muted">Submitted by {{ $import->submitter?->name ?? 'Former user' }} · {{ $import->created_at->diffForHumans() }}</p>
                                </div>
                                <x-ui.badge :variant="$badgeVariant">{{ str($import->status->value)->replace('_', ' ')->headline() }}</x-ui.badge>
                            </div>

                            @if ($import->rows_processed > 0 || in_array($import->status, [GeographyImportStatus::Completed, GeographyImportStatus::CompletedWithErrors], true))
                                <dl class="mt-3 grid grid-cols-2 gap-3 text-xs sm:grid-cols-5">
                                    <div><dt class="text-muted">Rows imported</dt><dd class="mt-1 font-semibold text-foreground">{{ $import->rows_imported }}</dd></div>
                                    <div><dt class="text-muted">Rows rejected</dt><dd class="mt-1 font-semibold text-foreground">{{ $import->rows_rejected }}</dd></div>
                                    <div><dt class="text-muted">Inserted</dt><dd class="mt-1 font-semibold text-foreground">{{ $import->geographies_inserted }}</dd></div>
                                    <div><dt class="text-muted">Updated</dt><dd class="mt-1 font-semibold text-foreground">{{ $import->geographies_updated }}</dd></div>
                                    <div><dt class="text-muted">Unchanged</dt><dd class="mt-1 font-semibold text-foreground">{{ $import->geographies_unchanged }}</dd></div>
                                </dl>
                            @endif

                            @if ($import->failure_reason)
                                <p class="mt-3 text-sm text-danger">{{ $import->failure_reason }}</p>
                                @if ($import->rows_imported > 0)
                                    <p class="mt-1 text-sm text-muted">Only {{ $import->rows_imported }} rows were imported before the failure. Upload the spreadsheet again to complete the remaining rows; existing geography codes will be reused.</p>
                                @endif
                            @endif
                            @if ($import->row_errors)
                                <details class="mt-3 text-sm"><summary class="cursor-pointer font-semibold text-foreground">Review rejected rows</summary><ul class="mt-2 space-y-2 text-muted">@foreach ($import->row_errors as $error)<li><span class="font-semibold text-foreground">Row {{ $error['row'] }}:</span> {{ implode(' ', $error['messages']) }}</li>@endforeach</ul></details>
                                @if ($import->rows_rejected > count($import->row_errors))
                                    <p class="mt-2 text-xs text-muted">Showing the first {{ count($import->row_errors) }} of {{ $import->rows_rejected }} rejected rows.</p>
                                @endif
                            @endif
                        </article>
                    @endforeach
                </div>
            @endif
        </x-ui.panel>
    </div>

    @if ($modal === 'delete-all')
        <x-ui.modal title="Delete all subnational geographies" description="This permanently removes every region, zone, woreda, and kebele in this country." :close-url="route('administration.geographies')">
            <form wire:submit="deleteAllSubnationalGeographies" class="space-y-4">
                <x-ui.alert variant="warning" title="This cannot be undone">{{ $this->subnationalGeographyCount }} subnational geographies will be deleted. The national geography and recent import history will remain. Deletion is blocked while an import is running or geographies are in use.</x-ui.alert>
                <x-ui.validation-summary title="Deletion could not be completed" />
                <x-ui.input id="geography-delete-confirmation" label="Type DELETE to confirm" wire:model="deleteConfirmation" autocomplete="off" required />
                @error('deleteConfirmation')<p class="text-sm text-danger" role="alert">{{ $message }}</p>@enderror
                <div class="flex justify-end gap-2">
                    <x-ui.button :href="route('administration.geographies')" variant="secondary">Cancel</x-ui.button>
                    <x-ui.button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="deleteAllSubnationalGeographies">Delete all subnational</x-ui.button>
                </div>
            </form>
        </x-ui.modal>
    @endif

    @if (in_array($modal, ['create', 'edit'], true))
        <x-ui.modal :title="$modal === 'edit' ? 'Edit geography' : 'New geography'" description="Use a stable code and identify the place's level and parent." :close-url="route('administration.geographies')">
            <form wire:submit="saveGeography" class="space-y-4">
                <x-ui.validation-summary title="Geography requires attention" />
                <x-ui.input id="geography-name" label="Name" wire:model.live.blur="name" required />
                <x-ui.input id="geography-code" label="Stable code" hint="Codes cannot be changed after creation." wire:model="code" :readonly="$modal === 'edit'" required />
                <x-ui.select id="geography-level" label="Level" wire:model="level" required><option value="">Select a level</option>@foreach (GeographyLevel::cases() as $option)<option value="{{ $option->value }}">{{ str($option->value)->lower()->headline() }}</option>@endforeach</x-ui.select>
                <x-ui.select id="geography-parent" label="Parent geography" wire:model="parentId"><option value="">No parent</option>@foreach ($this->parents as $parent)<option value="{{ $parent->id }}">{{ $parent->name }} ({{ str($parent->level->value)->lower()->headline() }})</option>@endforeach</x-ui.select>
                <x-ui.checkbox label="Available for new grants" wire:model="isActive" />
                <div class="flex justify-end gap-2"><x-ui.button :href="route('administration.geographies')" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit">Save geography</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif

    @if ($modal === 'import')
        <x-ui.modal title="Import geographies" description="Upload a spreadsheet, then map its columns to the configured geography hierarchy." :close-url="route('administration.geographies')">
            @if ($importStep === 'upload')
                <form wire:submit="prepareGeographyImport" class="space-y-4">
                    <x-ui.validation-summary title="Spreadsheet requires attention" />
                    <x-ui.alert variant="info" title="National geography is preserved">Do not include national geography columns. Imported Regions will be placed beneath the existing national geography automatically.</x-ui.alert>
                    <x-ui.input id="geography-import-file" label="Geography spreadsheet" type="file" wire:model="importFile" accept=".csv,.xlsx" hint="CSV or XLSX, up to 12 MB. The first row must contain unique column headings." required />
                    <p wire:loading wire:target="importFile" class="text-xs text-muted">Reading spreadsheet...</p>
                    <div class="flex justify-end gap-2"><x-ui.button :href="route('administration.geographies')" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="importFile,prepareGeographyImport">Continue to mapping</x-ui.button></div>
                </form>
            @else
                <form wire:submit="queueGeographyImport" class="space-y-5">
                    <x-ui.validation-summary title="Column mapping requires attention" />
                    <div class="rounded-md border border-border bg-surface-muted p-4 text-sm text-muted"><p class="font-semibold text-foreground">{{ $importFile?->getClientOriginalName() }}</p><p class="mt-1">Map Region first, then any contiguous deeper levels. Leave both selectors empty to stop at a level.</p></div>
                    @foreach ($this->importableLevels as $levelOption)
                        <fieldset class="rounded-md border border-border p-4">
                            <legend class="px-1 text-sm font-semibold text-foreground">{{ str($levelOption->value)->headline() }}</legend>
                            <div class="grid gap-4 sm:grid-cols-2">
                                <x-ui.select id="{{ $levelOption->value }}-code-column" label="Code column" wire:model="importMapping.{{ $levelOption->value }}.code" :required="$levelOption === GeographyLevel::Region"><option value="">Do not import this level</option>@foreach ($importHeaders as $header)<option value="{{ $header }}">{{ $header }}</option>@endforeach</x-ui.select>
                                <x-ui.select id="{{ $levelOption->value }}-name-column" label="Name column" wire:model="importMapping.{{ $levelOption->value }}.name" :required="$levelOption === GeographyLevel::Region"><option value="">Do not import this level</option>@foreach ($importHeaders as $header)<option value="{{ $header }}">{{ $header }}</option>@endforeach</x-ui.select>
                            </div>
                            @error("importMapping.{$levelOption->value}")<p class="mt-2 text-xs text-danger" role="alert">{{ $message }}</p>@enderror
                        </fieldset>
                    @endforeach
                    <div class="flex flex-col-reverse justify-end gap-2 sm:flex-row"><x-ui.button type="button" variant="secondary" wire:click="returnToImportUpload">Back</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="queueGeographyImport">Queue import</x-ui.button></div>
                </form>
            @endif
        </x-ui.modal>
    @endif
</div>
