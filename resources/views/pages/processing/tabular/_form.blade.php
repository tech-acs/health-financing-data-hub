@if ($errors->any())
    <x-ui.alert variant="danger" title="Configuration needs attention"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></x-ui.alert>
@endif
<form wire:submit="save" class="space-y-4">
    <x-ui.select id="reference-version" label="Lake series and reference version" wire:model="form.versionId" required>
        <option value="">Select an authorized CSV version</option>
        @foreach ($this->inputs as $input)<option value="{{ $input->id }}">{{ $input->edition->series->name }} · {{ $input->edition->coverage }} · v{{ $input->version_number }} (#{{ $input->id }})</option>@endforeach
    </x-ui.select>
    <div class="grid gap-4 md:grid-cols-2">
        <x-ui.input id="configuration-name" label="Configuration name" wire:model="form.name" required />
        <x-ui.input id="target-series" label="Target warehouse series key" wire:model="form.targetSeries" hint="Use lowercase letters, digits, underscores or hyphens. Changed field meanings require a new target series." required />
    </div>
    <x-ui.textarea id="description" label="Dataset description" wire:model="form.description" required />
    <fieldset class="space-y-4">
        <legend class="font-semibold text-foreground">Explicit CSV interpretation</legend>
        <p class="text-sm text-muted">Settings are never guessed. Standard double quotes and doubled-quote escaping preserve multiline fields. A conflicting BOM or malformed input blocks preparation.</p>
        <div class="grid gap-4 md:grid-cols-2">
            <x-ui.select id="csv-encoding" label="CSV encoding" wire:model="form.encoding" required>
                @foreach (['UTF-8', 'UTF-16LE', 'UTF-16BE', 'Windows-1252', 'ISO-8859-1'] as $encoding)<option value="{{ $encoding }}">{{ $encoding }}</option>@endforeach
            </x-ui.select>
            <x-ui.select id="csv-delimiter" label="CSV delimiter" wire:model="form.delimiter" required>
                <option value=",">Comma (,)</option><option value=";">Semicolon (;)</option><option value="tab">Tab</option><option value="|">Pipe (|)</option>
            </x-ui.select>
        </div>
        <x-ui.select id="header-mode" label="Header handling" wire:model.live="form.headerMode" required>
            <option value="row">One selected header record</option><option value="none">Headerless input</option>
        </x-ui.select>
        @if ($form->headerMode === 'row')
            <x-ui.input id="header-record" label="Header logical record (1-based)" type="number" min="1" max="10000" wire:model="form.headerRecord" hint="Quoted multiline fields count as one record. Earlier records are explicitly excluded as pre-header material; no multi-row headers are combined." required />
            <fieldset class="space-y-3">
                <legend class="font-semibold text-foreground">Expected source headers</legend>
                <p class="text-sm text-muted">One exact label per position. Preserve embedded newlines, spaces, blank labels and duplicates. Output names below must be explicitly unique.</p>
                @foreach ($form->headers as $position => $label)
                    <div wire:key="source-header-{{ $position }}">
                        <x-ui.textarea :id="'source-header-'.$position" :label="'Source column '.($position + 1).' label'" wire:model="form.headers.{{ $position }}" rows="2" />
                    </div>
                @endforeach
                <div class="flex flex-wrap gap-3">
                    <x-ui.button type="button" variant="secondary" wire:click="addHeader" :disabled="count($form->headers) >= 1000">Add source column</x-ui.button>
                    <x-ui.button type="button" variant="secondary" wire:click="removeHeader" :disabled="count($form->headers) <= 1">Remove last source column</x-ui.button>
                </div>
            </fieldset>
        @else
            <x-ui.input id="expected-width" label="Expected source column count" type="number" min="1" max="1000" wire:model="form.expectedWidth" required />
            <x-ui.alert variant="warning" title="Weaker structural assurance">Without headers, only positions and record widths identify fields. Reordered columns cannot be detected from labels.</x-ui.alert>
            <x-ui.checkbox id="headerless-acknowledged" label="I acknowledge the weaker structural assurance of headerless input" wire:model="form.headerlessAcknowledged" />
        @endif
    </fieldset>
    <x-ui.input id="coverage" label="Manager-declared output coverage" wire:model="form.coverage" hint="Leave empty to inherit the lake edition coverage." />
    <fieldset class="space-y-4">
        <legend class="font-semibold text-foreground">Ordered output fields</legend>
        @foreach ($form->fields as $index => $field)
            <div wire:key="field-{{ $index }}" class="grid gap-3 rounded-md border border-border p-4 md:grid-cols-2">
                <x-ui.input :id="'position-'.$index" label="Source column position (1-based)" type="number" min="1" wire:model="form.fields.{{ $index }}.position" required />
                <x-ui.input :id="'field-name-'.$index" label="Unique output name" wire:model="form.fields.{{ $index }}.name" required />
                <x-ui.input :id="'meaning-'.$index" label="Field meaning" wire:model="form.fields.{{ $index }}.meaning" required />
                <x-ui.checkbox :id="'required-'.$index" label="Require a nonempty text value" wire:model="form.fields.{{ $index }}.required" />
            </div>
        @endforeach
    </fieldset>
    <div class="flex flex-wrap gap-3">
        <x-ui.button type="button" variant="secondary" wire:click="addField">Add output field</x-ui.button>
        <x-ui.button type="button" variant="secondary" wire:click="removeField" :disabled="count($form->fields) <= 1">Remove last field</x-ui.button>
    </div>
    <x-ui.checkbox id="requires-review" label="Require independent admission review (admission remains blocked until review support is available)" wire:model="form.requiresReview" />
    <p class="text-sm text-muted">Values remain text; empty cells become null with an explicit empty source state. No trimming or type inference is applied.</p>
    <x-ui.button type="submit" wire:loading.attr="disabled">Save draft</x-ui.button>
    <p wire:loading role="status" class="text-sm text-muted">Saving configuration…</p>
</form>
