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
        <x-ui.input id="target-series" label="Target warehouse series key" wire:model="form.targetSeries" hint="Use lowercase letters, digits, underscores or hyphens." required />
    </div>
    <x-ui.textarea id="description" label="Dataset description" wire:model="form.description" required />
    <x-ui.input id="grain" label="Record grain" wire:model="form.grain" hint="Describe what one output record represents. If omitted, the grain is unverified." />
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
    <details class="space-y-4">
        <summary class="cursor-pointer font-semibold focus-visible:outline focus-visible:outline-primary">Resolve a changed target contract</summary>
        <p class="text-sm text-muted">A material change requires a new target series or an explicit compatibility decision. Inspect an authorized existing dataset in that series first. The decision applies to its exact field contract and this saved revision; later changes need another decision.</p>
        <x-ui.input id="compatibility-baseline" label="Authorized warehouse dataset ID" type="number" min="1" wire:model="form.compatibilityBaselineId" />
        <x-ui.textarea id="compatibility-reason" label="Why the changed contract remains compatible" wire:model="form.compatibilityReason" />
        <x-ui.checkbox id="compatibility-acknowledged" label="I reviewed the baseline and declare this revision compatible" wire:model="form.compatibilityAcknowledged" />
    </details>
    <fieldset class="space-y-4">
        <legend class="font-semibold text-foreground">Ordered output fields</legend>
        <p class="text-sm text-muted">Fields appear in the order below. Select source positions in any order to reorder output; unselected columns are excluded. Required columns must exist even when missing values are allowed.</p>
        @foreach ($form->fields as $index => $field)
            <div wire:key="field-{{ $index }}" class="grid gap-3 rounded-md border border-border p-4 md:grid-cols-2">
                <x-ui.input :id="'position-'.$index" label="Source column position (1-based)" type="number" min="1" wire:model="form.fields.{{ $index }}.position" required />
                <x-ui.input :id="'field-name-'.$index" label="Unique output name" wire:model="form.fields.{{ $index }}.name" required />
                <x-ui.input :id="'meaning-'.$index" label="Field meaning" wire:model="form.fields.{{ $index }}.meaning" required />
                <x-ui.checkbox :id="'required-'.$index" label="Require a value" wire:model="form.fields.{{ $index }}.required" />
                <x-ui.select :id="'type-'.$index" label="Declared type" wire:model.live="form.fields.{{ $index }}.type">
                    @foreach (['text', 'integer', 'decimal', 'boolean', 'date'] as $type)<option value="{{ $type }}">{{ ucfirst($type) }}</option>@endforeach
                </x-ui.select>
                <x-ui.input :id="'unit-'.$index" label="Unit (if applicable)" wire:model="form.fields.{{ $index }}.unit" />
                <x-ui.checkbox :id="'trim-'.$index" label="Trim surrounding whitespace before interpretation" wire:model="form.fields.{{ $index }}.trim" />
                <x-ui.textarea :id="'missing-'.$index" label="Missing tokens (one exact token per line)" wire:model="form.missingTokens.{{ $index }}" hint="Empty cells are missing. Tokens are case-sensitive and matched after configured trimming." />
                @if (in_array($field['type'] ?? 'text', ['integer', 'decimal'], true))
                    <x-ui.select :id="'group-'.$index" label="Grouping separator" wire:model="form.fields.{{ $index }}.group_separator">
                        <option value="">None</option><option value=",">Comma</option><option value=".">Period</option><option value=" ">Space</option>
                    </x-ui.select>
                @endif
                @if (($field['type'] ?? 'text') === 'decimal')
                    <x-ui.select :id="'decimal-'.$index" label="Decimal separator" wire:model="form.fields.{{ $index }}.decimal_separator">
                        <option value="">Select explicitly</option><option value=".">Period</option><option value=",">Comma</option>
                    </x-ui.select>
                    <x-ui.input :id="'precision-'.$index" label="Precision (total digits)" type="number" min="1" max="1000" wire:model="form.fields.{{ $index }}.precision" required />
                    <x-ui.input :id="'scale-'.$index" label="Scale (fraction digits)" type="number" min="0" max="1000" wire:model="form.fields.{{ $index }}.scale" required />
                @elseif (($field['type'] ?? 'text') === 'boolean')
                    <x-ui.textarea :id="'true-'.$index" label="True tokens (one per line)" wire:model="form.trueTokens.{{ $index }}" required />
                    <x-ui.textarea :id="'false-'.$index" label="False tokens (one per line)" wire:model="form.falseTokens.{{ $index }}" required />
                @elseif (($field['type'] ?? 'text') === 'date')
                    <x-ui.select :id="'date-'.$index" label="Exact date format" wire:model="form.fields.{{ $index }}.date_format" required>
                        <option value="">Select explicitly</option>
                        @foreach (['Y-m-d', 'd/m/Y', 'm/d/Y', 'd.m.Y', 'Y/m/d', 'Ymd'] as $format)<option value="{{ $format }}">{{ $format }}</option>@endforeach
                    </x-ui.select>
                @endif
            </div>
        @endforeach
    </fieldset>
    <div class="flex flex-wrap gap-3">
        <x-ui.button type="button" variant="secondary" wire:click="addField">Add output field</x-ui.button>
        <x-ui.button type="button" variant="secondary" wire:click="removeField" :disabled="count($form->fields) <= 1">Remove last field</x-ui.button>
    </div>
    <details class="space-y-4">
        <summary class="cursor-pointer font-semibold focus-visible:outline focus-visible:outline-primary">Exclusions and composite key</summary>
        <p class="text-sm text-muted">Exclusions use original logical records, including headers. Ranges are inclusive; use the same start and end for one record. Blank means every original cell is empty, before trimming or column selection.</p>
        <x-ui.checkbox id="exclude-blank" label="Exclude entirely blank records" wire:model="form.excludeBlankRows" />
        @foreach ($form->exclusions as $index => $exclusion)
            <div wire:key="exclusion-{{ $index }}" class="grid gap-3 md:grid-cols-3">
                <x-ui.input :id="'exclude-from-'.$index" label="First original record" type="number" min="1" max="10000" wire:model="form.exclusions.{{ $index }}.from" required />
                <x-ui.input :id="'exclude-to-'.$index" label="Last original record" type="number" min="1" max="10000" wire:model="form.exclusions.{{ $index }}.to" required />
                <x-ui.input :id="'exclude-reason-'.$index" label="Exclusion reason" wire:model="form.exclusions.{{ $index }}.reason" required />
            </div>
        @endforeach
        <div class="flex flex-wrap gap-3">
            <x-ui.button type="button" variant="secondary" wire:click="addExclusion">Add exclusion</x-ui.button>
            <x-ui.button type="button" variant="secondary" wire:click="removeExclusion" :disabled="$form->exclusions === []">Remove last exclusion</x-ui.button>
        </div>
        <x-ui.textarea id="unique-key" label="Unique key output names (one per line; optional)" wire:model="form.uniqueKey" hint="Every key must be complete and unique after conversion. Any missing or duplicate key blocks the whole candidate." />
    </details>
    <x-ui.checkbox id="requires-review" label="Require independent admission review (admission remains blocked until review support is available)" wire:model="form.requiresReview" />
    <p class="text-sm text-muted">Numbers remain exact, dates become ISO dates and booleans become true or false. Missing states remain distinct from zero. No inference, rounding or partial admission.</p>
    <x-ui.button type="submit" wire:loading.attr="disabled">Save draft</x-ui.button>
    <p wire:loading role="status" class="text-sm text-muted">Saving configuration…</p>
</form>
