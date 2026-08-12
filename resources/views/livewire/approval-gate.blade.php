<div aria-live="polite">
    <form wire:submit="check({{ $workId ?: 0 }}, '{{ $action }}')" class="flex flex-wrap items-end gap-3">
        <x-ui.input id="approval-work-id" label="Approval work ID" type="number" wire:model="workId" />
        <x-ui.select id="approval-action" label="Action" wire:model="action">
            @foreach (config('health_financing.roles.approver.actions') as $availableAction)
                <option value="{{ $availableAction }}">{{ str($availableAction)->after(':')->title() }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.button type="submit">Check permission</x-ui.button>
    </form>
    @if ($decision)
        <span class="text-sm text-muted">Approval decision: {{ $decision }}</span>
    @endif
</div>
