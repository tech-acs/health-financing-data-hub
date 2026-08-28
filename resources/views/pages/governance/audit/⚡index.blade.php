<?php

declare(strict_types=1);

use App\Models\AuthorizationEvent;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'status', except: 'all')]
    public string $statusFilter = 'all';

    public function mount(): void
    {
        if (! in_array($this->statusFilter, ['all', 'allowed', 'blocked', 'recorded'], true)) {
            $this->statusFilter = 'all';
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function events()
    {
        return AuthorizationEvent::query()
            ->with(['actor', 'target'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when($this->statusFilter === 'allowed', fn ($query) => $query->where('decision', 'allowed'))
            ->when($this->statusFilter === 'blocked', fn ($query) => $query->where('decision', 'blocked'))
            ->when($this->statusFilter === 'recorded', fn ($query) => $query->whereNull('decision'))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('event_type', 'like', $search)
                        ->orWhere('work_type', 'like', $search)
                        ->orWhere('action', 'like', $search)
                        ->orWhere('reason', 'like', $search)
                        ->orWhereHas('actor', fn ($query) => $query->where('name', 'like', $search))
                        ->orWhereHas('target', fn ($query) => $query->where('name', 'like', $search));
                });
            })
            ->latest()
            ->paginate(25);
    }

    #[Computed]
    public function statusCounts(): array
    {
        $query = AuthorizationEvent::query()
            ->where('country_code', config('health_financing.instance.country_code'))
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';
                $query->where(function ($query) use ($search): void {
                    $query->where('event_type', 'like', $search)
                        ->orWhere('work_type', 'like', $search)
                        ->orWhere('action', 'like', $search)
                        ->orWhere('reason', 'like', $search)
                        ->orWhereHas('actor', fn ($query) => $query->where('name', 'like', $search))
                        ->orWhereHas('target', fn ($query) => $query->where('name', 'like', $search));
                });
            });

        return [
            'all' => (clone $query)->count(),
            'allowed' => (clone $query)->where('decision', 'allowed')->count(),
            'blocked' => (clone $query)->where('decision', 'blocked')->count(),
            'recorded' => (clone $query)->whereNull('decision')->count(),
        ];
    }

    public function render(): mixed
    {
        abort_unless(auth()->user()?->can('view governance audit'), 403);

        return $this->view();
    }
};
?>

<div class="space-y-6">
    <x-layout.breadcrumbs :items="[['label' => 'Overview', 'url' => route('dashboard')], ['label' => 'Governance'], ['label' => 'Governance audit']]" />
    <x-layout.page-header eyebrow="Governance" title="Governance audit" description="Review immutable authorization and approval events for this country instance." />

    <div class="max-w-md"><x-data.search-input id="audit-search" wire:model.live.debounce.300ms="search" placeholder="Actor, event, action, or reason" /></div>
    <x-ui.panel title="Immutable event ledger" description="This ledger records authorization decisions, role changes, and approval activity. Events cannot be edited or deleted.">
        <x-ui.tabs aria-label="Governance audit status tabs"><x-ui.tab :href="route('workspace.governance.audit', ['status' => 'all', 'q' => $this->search])" wire:navigate :active="$this->statusFilter === 'all'">All <span class="text-xs font-normal text-muted">({{ $this->statusCounts['all'] }})</span></x-ui.tab><x-ui.tab :href="route('workspace.governance.audit', ['status' => 'allowed', 'q' => $this->search])" wire:navigate :active="$this->statusFilter === 'allowed'">Allowed <span class="text-xs font-normal text-muted">({{ $this->statusCounts['allowed'] }})</span></x-ui.tab><x-ui.tab :href="route('workspace.governance.audit', ['status' => 'blocked', 'q' => $this->search])" wire:navigate :active="$this->statusFilter === 'blocked'">Blocked <span class="text-xs font-normal text-muted">({{ $this->statusCounts['blocked'] }})</span></x-ui.tab><x-ui.tab :href="route('workspace.governance.audit', ['status' => 'recorded', 'q' => $this->search])" wire:navigate :active="$this->statusFilter === 'recorded'">Recorded <span class="text-xs font-normal text-muted">({{ $this->statusCounts['recorded'] }})</span></x-ui.tab></x-ui.tabs>
        <x-data.table class="hidden md:block"><table class="min-w-full text-left"><caption class="sr-only">Governance audit events</caption><thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Event</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Actor</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Subject</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Outcome</th><th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-muted">Recorded</th></tr></thead><tbody class="divide-y divide-border">@forelse ($this->events as $event)<tr wire:key="audit-event-{{ $event->id }}"><td class="px-5 py-4"><p class="font-medium text-foreground">{{ str($event->event_type)->replace('_', ' ')->headline() }}</p><p class="mt-1 text-xs text-muted">{{ $event->work_type ? str($event->work_type)->headline() : 'Authorization' }}{{ $event->action ? ' · '.str($event->action)->replace('_', ' ')->headline() : '' }}</p></td><td class="px-5 py-4 text-sm text-muted">{{ $event->actor?->name ?? 'Unknown' }}</td><td class="px-5 py-4 text-sm text-muted">{{ $event->target?->name ?? ($event->subject_owner_id ? 'User #'.$event->subject_owner_id : 'Instance event') }}</td><td class="px-5 py-4"><x-ui.badge :variant="$event->decision === 'allowed' ? 'success' : ($event->decision === 'blocked' ? 'danger' : 'neutral')">{{ $event->decision ? str($event->decision)->headline() : 'Recorded' }}</x-ui.badge></td><td class="px-5 py-4 text-sm text-muted">{{ $event->created_at?->toFormattedDateString() }}</td></tr>@empty<x-data.empty-row :colspan="5" title="No governance events match these filters" description="Recorded authorization and approval events will appear here." icon="governance" />@endforelse</tbody></table></x-data.table>
        <div class="divide-y divide-border md:hidden">@forelse ($this->events as $event)<article wire:key="mobile-audit-event-{{ $event->id }}" class="space-y-2 p-5"><div class="flex items-start justify-between gap-3"><p class="font-medium text-foreground">{{ str($event->event_type)->replace('_', ' ')->headline() }}</p><x-ui.badge :variant="$event->decision === 'allowed' ? 'success' : ($event->decision === 'blocked' ? 'danger' : 'neutral')">{{ $event->decision ? str($event->decision)->headline() : 'Recorded' }}</x-ui.badge></div><p class="text-xs text-muted">{{ $event->actor?->name ?? 'Unknown' }} · {{ $event->created_at?->toFormattedDateString() }}</p><p class="text-xs text-muted">{{ $event->reason ?? 'No reason recorded.' }}</p></article>@empty<x-ui.empty-state title="No governance events match these filters" description="Recorded authorization and approval events will appear here." icon="governance" />@endforelse</div>
        @if ($this->events->hasPages())<nav aria-label="Governance audit pagination" class="flex items-center justify-between gap-4 border-t border-border px-5 py-4 text-sm sm:px-6"><p class="text-muted">Showing {{ $this->events->firstItem() }}–{{ $this->events->lastItem() }} of {{ $this->events->total() }} events</p><div class="flex items-center gap-2"><x-ui.button type="button" size="sm" variant="secondary" wire:click="previousPage" :disabled="$this->events->onFirstPage()">Previous</x-ui.button><span class="text-xs text-muted">Page {{ $this->events->currentPage() }} of {{ $this->events->lastPage() }}</span><x-ui.button type="button" size="sm" variant="secondary" wire:click="nextPage" :disabled="! $this->events->hasMorePages()">Next</x-ui.button></div></nav>@endif
    </x-ui.panel>
</div>
