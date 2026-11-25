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
    <x-ui.textarea id="headers" label="Expected source headers" wire:model="form.headers" hint="One exact label per line, in source order. Blank and duplicate labels are positional; do not trim them." required />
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
