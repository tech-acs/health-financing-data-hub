<?php

use App\Enums\SourcePeriodType;
use App\Models\ReportingPeriod;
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

    public ?string $modal = null;

    public string $label = '';

    public string $periodType = SourcePeriodType::FiscalYear->value;

    public string $startsOn = '';

    public string $endsOn = '';

    public function mount(): void
    {
        $this->modal = request()->query('modal');
    }

    public function savePeriod(): void
    {
        $this->authorize('create', ReportingPeriod::class);
        $validated = Validator::make([
            'label' => $this->label,
            'period_type' => $this->periodType,
            'starts_on' => $this->startsOn,
            'ends_on' => $this->endsOn,
        ], [
            'label' => ['required', 'string', 'max:100', Rule::unique('reporting_periods', 'label')->where('country_code', config('health_financing.instance.country_code'))],
            'period_type' => ['required', Rule::enum(SourcePeriodType::class)],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
        ])->validate();

        ReportingPeriod::query()->create([
            ...$validated,
            'period_id' => (string) str()->uuid(),
            'country_code' => config('health_financing.instance.country_code'),
            'is_active' => true,
        ]);

        $this->redirectRoute('administration.reporting-periods', ['saved' => '1']);
    }

    public function archivePeriod(int $periodId): void
    {
        $period = ReportingPeriod::query()->findOrFail($periodId);
        $this->authorize('update', $period);
        $period->update(['is_active' => false]);
        $this->redirectRoute('administration.reporting-periods', ['archived' => '1']);
    }

    public function reactivatePeriod(int $periodId): void
    {
        $period = ReportingPeriod::query()->findOrFail($periodId);
        $this->authorize('update', $period);
        $period->update(['is_active' => true]);
        $this->redirectRoute('administration.reporting-periods', ['reactivated' => '1']);
    }

    #[Computed]
    public function periods()
    {
        return ReportingPeriod::query()
            ->withCount('rounds')
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(fn ($query) => $query->where('label', 'like', $search)->orWhere('period_type', 'like', $search));
            })
            ->orderByDesc('starts_on')
            ->paginate(20);
    }

    public function render(): mixed
    {
        $this->authorize('viewAny', ReportingPeriod::class);

        return $this->view();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'System'], ['label' => 'Ingestion controls'], ['label' => 'Reporting periods']]" />
    <x-layout.page-header eyebrow="System" title="Reporting periods" description="Maintain the canonical time periods used by source authorizations and accounting rounds.">
        <x-slot name="actions"><x-ui.button :href="route('administration.reporting-periods', ['modal' => 'create'])"><x-ui.icon name="plus" size="4" /> Add reporting period</x-ui.button></x-slot>
    </x-layout.page-header>
    @if (request()->query('saved'))<x-ui.alert variant="success" title="Reporting period saved">The reporting-period catalogue has been updated.</x-ui.alert>@endif
    @if (request()->query('archived'))<x-ui.alert variant="info" title="Reporting period archived">It remains valid for historical records but cannot be selected for new grants or rounds.</x-ui.alert>@endif
    @if (request()->query('reactivated'))<x-ui.alert variant="success" title="Reporting period reactivated">It is available for new grants and rounds again.</x-ui.alert>@endif
    <div class="max-w-md"><x-data.search-input id="reporting-period-search" wire:model.live.debounce.300ms="search" placeholder="Search label or type" /></div>
    <x-ui.panel title="Reporting-period catalogue" description="Definitions are immutable after creation; archive a period to prevent future selection.">
        @if ($this->periods->isEmpty())<x-ui.empty-state title="No reporting periods match this search" description="Broaden the search or add a reporting period." icon="governance" />@else
            <x-data.table class="hidden md:block"><table class="min-w-full divide-y divide-border text-left"><caption class="sr-only">Reporting periods</caption><thead class="bg-surface-muted"><tr><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Period</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Dates</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Rounds</th><th class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Status</th><th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-muted">Actions</th></tr></thead><tbody class="divide-y divide-border">@foreach ($this->periods as $period)<tr wire:key="reporting-period-{{ $period->id }}"><td class="px-5 py-4"><p class="text-sm font-semibold text-foreground">{{ $period->label }}</p><p class="mt-1 text-xs text-muted">{{ str($period->period_type)->replace('_', ' ')->headline() }}</p></td><td class="px-5 py-4 text-sm text-muted">{{ $period->starts_on->toDateString() }} to {{ $period->ends_on->toDateString() }}</td><td class="px-5 py-4 text-sm text-muted">{{ $period->rounds_count }}</td><td class="px-5 py-4"><x-ui.badge :variant="$period->is_active ? 'success' : 'neutral'">{{ $period->is_active ? 'Active' : 'Archived' }}</x-ui.badge></td><td class="px-5 py-4 text-right"><x-ui.action-menu label="More actions for {{ $period->label }}">@if ($period->is_active)<button type="button" role="menuitem" wire:click="archivePeriod({{ $period->id }})" wire:confirm="Archive this reporting period? It will no longer be available for new grants or rounds." class="block w-full rounded px-3 py-2 text-left text-sm text-danger hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Archive</button>@else<button type="button" role="menuitem" wire:click="reactivatePeriod({{ $period->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-foreground hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Reactivate</button>@endif</x-ui.action-menu></td></tr>@endforeach</tbody></table></x-data.table>
            <div class="divide-y divide-border md:hidden">@foreach ($this->periods as $period)<article wire:key="mobile-reporting-period-{{ $period->id }}" class="space-y-3 p-5"><div class="flex items-start justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">{{ $period->label }}</h2><p class="mt-1 text-xs text-muted">{{ str($period->period_type)->replace('_', ' ')->headline() }}</p></div><x-ui.badge :variant="$period->is_active ? 'success' : 'neutral'">{{ $period->is_active ? 'Active' : 'Archived' }}</x-ui.badge></div><p class="text-sm text-muted">{{ $period->starts_on->toDateString() }} to {{ $period->ends_on->toDateString() }}</p><p class="text-xs text-muted">{{ $period->rounds_count }} accounting round(s)</p><x-ui.action-menu label="More actions for {{ $period->label }}">@if ($period->is_active)<button type="button" role="menuitem" wire:click="archivePeriod({{ $period->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-danger">Archive</button>@else<button type="button" role="menuitem" wire:click="reactivatePeriod({{ $period->id }})" class="block w-full rounded px-3 py-2 text-left text-sm text-foreground">Reactivate</button>@endif</x-ui.action-menu></article>@endforeach</div>
        @endif
        @if ($this->periods->hasPages())<div class="border-t border-border px-5 py-4"><x-ui.pagination :paginator="$this->periods" /></div>@endif
    </x-ui.panel>
    @if ($modal === 'create')<x-ui.modal title="New reporting period" description="Define a canonical period that can be reused by grants and accounting rounds." :close-url="route('administration.reporting-periods')"><form wire:submit="savePeriod" class="space-y-4"><x-ui.validation-summary title="Reporting period requires attention" /><x-ui.input id="period-label" label="Period label" wire:model="label" required placeholder="FY 2024/25" /><x-ui.select id="period-type" label="Period type" wire:model="periodType" required>@foreach (SourcePeriodType::cases() as $periodTypeOption)<option value="{{ $periodTypeOption->value }}">{{ str($periodTypeOption->value)->replace('_', ' ')->headline() }}</option>@endforeach</x-ui.select><div class="grid gap-4 sm:grid-cols-2"><x-ui.input id="period-starts-on" label="Starts on" type="date" wire:model="startsOn" required /><x-ui.input id="period-ends-on" label="Ends on" type="date" wire:model="endsOn" required /></div><div class="flex justify-end gap-2"><x-ui.button :href="route('administration.reporting-periods')" variant="secondary">Cancel</x-ui.button><x-ui.button type="submit">Save reporting period</x-ui.button></div></form></x-ui.modal>@endif
</div>
