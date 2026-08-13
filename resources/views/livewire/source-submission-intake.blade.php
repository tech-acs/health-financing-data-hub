<div class="space-y-6">
    @if ($view === 'index')
        <x-layout.page-header eyebrow="Evidence and provenance" title="Sources" description="Submit governed Ethiopia source material and review the staged intake record.">
            <x-slot name="actions"><x-ui.button type="button" wire:click="create"><x-ui.icon name="plus" size="4" /> Add source</x-ui.button></x-slot>
        </x-layout.page-header>

        @if ($successMessage)
            <x-ui.alert variant="success" title="Source submitted">{{ $successMessage }}</x-ui.alert>
        @endif

        <x-ui.panel title="Intake workspace" description="Staged submissions remain linked to their authorization grant and submitting actor.">
            @if ($submissions->isEmpty())
                <x-ui.empty-state title="No source submissions yet" description="Accepted source submissions will appear here with their status, identity, and checksum." />
            @else
                <x-data.table class="hidden rounded-none border-0 md:block">
                    <table class="min-w-full divide-y divide-border text-left">
                        <caption class="sr-only">Source submissions</caption>
                        <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted sm:px-6">Source</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Channel</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Submitter</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Status</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Identity</th></tr></thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($submissions as $submission)
                                <tr wire:key="submission-{{ $submission->id }}"><td class="px-5 py-4 sm:px-6"><p class="text-sm font-semibold text-foreground">{{ $submission->source_name }}</p><p class="mt-1 text-xs text-muted">{{ $submission->publisher }} · {{ $submission->period }}</p></td><td class="px-5 py-4 text-sm text-muted">{{ str($submission->channel->name)->headline() }}</td><td class="px-5 py-4 text-sm text-muted">{{ $submission->submitter->name }}</td><td class="px-5 py-4"><x-ui.badge variant="success">{{ $submission->status->value }}</x-ui.badge></td><td class="px-5 py-4 text-xs text-muted"><span class="block">{{ $submission->submission_id }}</span>@if ($submission->checksum)<span class="mt-1 block">SHA-256 {{ $submission->checksum }}</span>@endif</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-data.table>
                <div class="divide-y divide-border md:hidden">
                    @foreach ($submissions as $submission)
                        <article wire:key="mobile-submission-{{ $submission->id }}" class="space-y-3 p-5"><div class="flex items-start justify-between gap-3"><div><h3 class="text-sm font-semibold text-foreground">{{ $submission->source_name }}</h3><p class="mt-1 text-xs text-muted">{{ $submission->publisher }} · {{ $submission->period }}</p></div><x-ui.badge variant="success">{{ $submission->status->value }}</x-ui.badge></div><dl class="grid grid-cols-2 gap-3 text-xs"><div><dt class="text-muted">Channel</dt><dd class="mt-1 font-medium text-foreground">{{ str($submission->channel->name)->headline() }}</dd></div><div><dt class="text-muted">Submitter</dt><dd class="mt-1 font-medium text-foreground">{{ $submission->submitter->name }}</dd></div><div class="col-span-2"><dt class="text-muted">Submission identity</dt><dd class="mt-1 break-all font-medium text-foreground">{{ $submission->submission_id }}</dd></div></dl></article>
                    @endforeach
                </div>
            @endif
        </x-ui.panel>

        @php
            $catalogueSources = [
                ['name' => 'WHO Global Health Expenditure Database', 'type' => 'International dataset', 'publisher' => 'WHO', 'updated' => '12 Aug 2026', 'status' => 'Verified', 'tone' => 'success', 'code' => 'WHO-GHED-2026'],
                ['name' => 'Ethiopia National Health Accounts 2022/23', 'type' => 'Statistical account', 'publisher' => 'Ministry of Health', 'updated' => '08 Aug 2026', 'status' => 'Verified', 'tone' => 'success', 'code' => 'NHA-ETH-2223'],
                ['name' => 'Household Consumption and Expenditure Survey', 'type' => 'Survey', 'publisher' => 'Ethiopian Statistical Service', 'updated' => '06 Aug 2026', 'status' => 'Under review', 'tone' => 'warning', 'code' => 'HCES-2015'],
                ['name' => 'IMF Government Finance Statistics', 'type' => 'International dataset', 'publisher' => 'International Monetary Fund', 'updated' => '01 Aug 2026', 'status' => 'Verified', 'tone' => 'success', 'code' => 'IMF-GFS-2026'],
            ];
        @endphp

        <x-ui.panel title="Reference catalogue" description="Existing catalogue records remain available while submitted sources move through intake and staging.">
            <x-data.table class="hidden rounded-none border-0 md:block">
                <table class="min-w-full divide-y divide-border text-left">
                    <caption class="sr-only">Reference source catalogue</caption>
                    <thead class="bg-surface-muted"><tr><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted sm:px-6">Source</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Type</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Last updated</th><th scope="col" class="px-5 py-3 text-xs font-bold uppercase tracking-wider text-muted">Status</th></tr></thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($catalogueSources as $source)
                            <tr><td class="px-5 py-4 sm:px-6"><p class="text-sm font-semibold text-foreground">{{ $source['name'] }}</p><p class="mt-1 text-xs text-muted">{{ $source['publisher'] }} · {{ $source['code'] }}</p></td><td class="px-5 py-4 text-sm text-muted">{{ $source['type'] }}</td><td class="px-5 py-4 text-sm text-muted">{{ $source['updated'] }}</td><td class="px-5 py-4"><x-ui.badge :variant="$source['tone']">{{ $source['status'] }}</x-ui.badge></td></tr>
                        @endforeach
                    </tbody>
                </table>
            </x-data.table>
            <div class="space-y-4 md:hidden">
                @foreach ($catalogueSources as $source)
                    <article class="border-b border-border pb-4 last:border-0 last:pb-0"><div class="flex items-start justify-between gap-3"><div><h2 class="text-sm font-semibold text-foreground">{{ $source['name'] }}</h2><p class="mt-1 text-xs text-muted">{{ $source['publisher'] }}</p></div><x-ui.badge :variant="$source['tone']">{{ $source['status'] }}</x-ui.badge></div><p class="mt-3 text-xs text-muted">{{ $source['type'] }} · {{ $source['updated'] }} · {{ $source['code'] }}</p></article>
                @endforeach
            </div>
        </x-ui.panel>
    @else
        <x-layout.page-header eyebrow="Evidence and provenance" title="Add source" description="Submit a governed Ethiopia source with its metadata envelope.">
            <x-slot name="actions"><x-ui.button type="button" variant="secondary" wire:click="index"><x-ui.icon name="arrow-left" size="4" /> Back to sources</x-ui.button></x-slot>
        </x-layout.page-header>

        <x-ui.panel title="Source submission" description="Use the same metadata envelope for a file, labelled external reference, or controlled manual fallback.">
            <form wire:submit="submit" class="space-y-6">
                <div class="grid gap-4 md:grid-cols-3">
                    <x-ui.select id="channel" label="Submission channel" wire:model.live="channel" required>
                        @foreach ($channels as $submissionChannel)
                            <option value="{{ $submissionChannel->value }}">{{ str($submissionChannel->name)->headline() }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.select id="grant-id" label="Active authorization grant" wire:model="grantId" required>
                        <option value="">Select an authorized source</option>
                        @foreach ($grants as $grant)
                            <option value="{{ $grant->id }}">{{ $grant->source_name }} ({{ $grant->sourceOwner->name }})</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.input id="publisher" label="Publisher" wire:model="publisher" required />
                </div>

                <div class="grid gap-4 md:grid-cols-2">
                    <x-ui.input id="source-name" label="Source or dataset identity" wire:model="sourceName" required />
                    <x-ui.input id="source-system" label="Source system or dataset" wire:model="sourceSystem" required />
                    <x-ui.input id="concepts" label="Concept coverage" hint="Separate multiple concepts with commas." wire:model="concepts" required />
                    <x-ui.input id="period" label="Reporting period" wire:model="period" required />
                    <x-ui.input id="period-type" label="Period type" wire:model="periodType" required />
                    <x-ui.input id="geography" label="Geography" wire:model="geography" required />
                    <x-ui.input id="grain" label="Geographic/data grain" wire:model="grain" required />
                    <x-ui.input id="format" label="Schema or format" placeholder="CSV, XLSX, JSON" wire:model="format" required />
                    <x-ui.input id="units" label="Units" wire:model="units" required />
                    <x-ui.input id="currency-basis" label="Currency basis" wire:model="currencyBasis" required />
                    <x-ui.input id="vintage" label="Source vintage" wire:model="vintage" required />
                    <x-ui.input id="extracted-at" type="datetime-local" label="Extraction time" wire:model="extractedAt" required />
                    <x-ui.input id="contact" label="Publisher contact" wire:model="contact" required />
                    <x-ui.input id="provenance-uri" type="url" label="Provenance URI" wire:model="provenanceUri" required />
                </div>

                @if ($channel === 'file')
                    <div class="space-y-1.5">
                        <label for="source-file" class="block text-sm font-medium text-foreground">Source payload</label>
                        <input id="source-file" type="file" wire:model="file" class="block w-full rounded-md border border-border bg-surface px-3 py-2 text-sm text-foreground file:mr-3 file:rounded file:border-0 file:bg-surface-muted file:px-3 file:py-1.5 file:text-sm file:font-semibold" required />
                        <p class="text-xs text-muted">Maximum 100 MB. The stored file is preserved losslessly for downstream staging.</p>
                        @error('file')<p class="text-xs text-danger">{{ $message }}</p>@enderror
                    </div>
                @else
                    <x-ui.input id="external-reference" type="url" label="Labelled external reference" hint="Required for external-reference submissions; optional for manual fallback." wire:model="externalReference" />
                @endif

                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-border pt-5">
                    <p class="text-xs text-muted">Authorization, country scope, and required metadata are checked before a record becomes staged.</p>
                    <x-ui.button type="submit"><span wire:loading.remove wire:target="submit">Submit source</span><span wire:loading wire:target="submit">Submitting...</span></x-ui.button>
                </div>
                @if ($errors->any())
                    <x-ui.alert variant="danger" title="Submission could not be accepted">
                        <ul class="list-disc space-y-1 pl-5">
                            @foreach ($errors->all() as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    </x-ui.alert>
                @endif
            </form>
        </x-ui.panel>
    @endif
</div>
