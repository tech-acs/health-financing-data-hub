<?php

function elementClass(string $html, string $element): ?string
{
    preg_match('/<'.$element.'[^>]*class="([^"]*)"/', $html, $matches);

    return $matches[1] ?? null;
}

it('applies the caller class to the x-ui.input wrapper, not the control', function () {
    $html = (string) $this->blade('<x-ui.input class="mt-5" label="Email" name="email" />');

    expect(elementClass($html, 'div'))->toContain('mt-5')
        ->and(elementClass($html, 'label'))->toContain('mb-1.5')
        ->and(elementClass($html, 'input'))->not->toContain('mt-5');
});

it('applies the caller class to the x-ui.select wrapper, not the control', function () {
    $html = (string) $this->blade('<x-ui.select class="sm:max-w-xs" label="Status" name="status"><option value="all">All</option></x-ui.select>');

    expect(elementClass($html, 'div'))->toContain('sm:max-w-xs')
        ->and(elementClass($html, 'label'))->toContain('mb-1.5')
        ->and(elementClass($html, 'select'))->not->toContain('sm:max-w-xs');
});

it('reserves right padding on x-ui.select for the native chevron', function () {
    $html = (string) $this->blade('<x-ui.select label="Status" name="status"><option value="all">All</option></x-ui.select>');

    expect(elementClass($html, 'select'))->toContain('pl-3')->toContain('pr-10')->not->toContain('px-3');
});

it('allows x-ui.select to use a smaller control text size', function () {
    $html = (string) $this->blade('<x-ui.select text-size="xs" label="Status" name="status"><option value="all">All</option></x-ui.select>');

    expect(elementClass($html, 'select'))->toContain('text-xs')->not->toContain('text-sm');
});

it('applies the caller class to the x-ui.textarea wrapper, not the control', function () {
    $html = (string) $this->blade('<x-ui.textarea class="md:col-span-2" label="Definition" name="definition" />');

    expect(elementClass($html, 'div'))->toContain('md:col-span-2')
        ->and(elementClass($html, 'label'))->toContain('mb-1.5')
        ->and(elementClass($html, 'textarea'))->not->toContain('md:col-span-2');
});

it('applies the caller class to the x-ui.checkbox wrapper, not the control', function () {
    $html = (string) $this->blade('<x-ui.checkbox class="mt-5" label="Remember me" name="remember" />');

    expect(elementClass($html, 'label'))->toContain('inline-flex')->toContain('mt-5')
        ->and(elementClass($html, 'input'))->not->toContain('mt-5');
});

it('renders vertical spacing between stacked fields on the login page', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('<div class="mt-5">', false);
});

it('renders a tag input bound to a Livewire array property', function () {
    $html = (string) $this->blade('<x-ui.tag-input label="Periods" property="periods" placeholder="e.g. 2024" hint="Type a period and press Enter." />');

    expect($html)
        ->toContain("property: 'periods'")
        ->toContain('$wire.$set(this.property')
        ->toContain('x-for="(item, index) in $wire[property]"')
        ->toContain('Type a period and press Enter')
        ->toContain("aria-label=\"'Remove '+item");
});

it('renders hint text under the control', function () {
    $html = (string) $this->blade('<x-ui.input id="ratio" label="Split ratio" hint="Documented justification for the split ratio." />');

    expect($html)
        ->toContain('Documented justification for the split ratio.')
        ->toContain('mt-1 text-xs leading-5 text-muted')
        ->toContain('id="ratio-hint"')
        ->toContain('aria-describedby="ratio-hint"');
});

it('does not render an empty hint footer when no hint is present', function () {
    $html = (string) $this->blade('<x-ui.input label="Split ratio" />');

    expect($html)->not->toContain('-hint')
        ->and($html)->not->toContain('min-h-5');
});

it('renders hints on x-ui.select and x-ui.textarea', function () {
    $select = (string) $this->blade('<x-ui.select id="status" label="Status" hint="Choose the review state."><option>Verified</option></x-ui.select>');
    $textarea = (string) $this->blade('<x-ui.textarea id="basis" label="Split basis" hint="Documented justification for the split ratio." />');

    expect($select)
        ->toContain('Choose the review state.')
        ->toContain('id="status-hint"')
        ->toContain('aria-describedby="status-hint"')
        ->and($textarea)
        ->toContain('Documented justification for the split ratio.')
        ->toContain('id="basis-hint"')
        ->toContain('aria-describedby="basis-hint"');
});

it('marks required product fields visibly and accessibly', function () {
    $input = (string) $this->blade('<x-ui.input label="Name" wire:model="name" required />');
    $select = (string) $this->blade('<x-ui.select label="Status" wire:model="status" required><option>Ready</option></x-ui.select>');
    $textarea = (string) $this->blade('<x-ui.textarea label="Reason" wire:model="reason" required />');
    $checkbox = (string) $this->blade('<x-ui.checkbox label="Confirm" wire:model="confirmed" required />');
    $tagInput = (string) $this->blade('<x-ui.tag-input label="Periods" property="periods" required />');

    foreach ([$input, $select, $textarea, $checkbox, $tagInput] as $html) {
        expect($html)->toContain('aria-hidden="true" class="text-danger">*</span>')
            ->toContain('<span class="sr-only">(required)</span>');
    }
});

it('supports modified wire model bindings on input fields', function () {
    $input = (string) $this->blade('<x-ui.input label="Name" wire:model.live.blur="name" required />');

    expect($input)
        ->toContain('wire:model.live.blur="name"')
        ->toContain('aria-hidden="true" class="text-danger">*</span>');
});

it('does not add product markers to Jetstream authentication fields', function () {
    $html = $this->get(route('login'))->getContent();

    expect($html)->not->toContain('<span aria-hidden="true" class="text-danger">*</span>');
});

it('lets only hinted fields render a footer', function () {
    $hinted = (string) $this->blade('<x-ui.input label="Split ratio" hint="Fraction of the source value assigned." />');
    $plain = (string) $this->blade('<x-ui.input label="Split ratio" />');

    expect($hinted)->toContain('mt-1 text-xs leading-5 text-muted')
        ->and($plain)->not->toContain('min-h-5');
});

it('keeps validation errors accessible without a hint', function () {
    $html = (string) $this->blade('<x-ui.input id="ratio" label="Split ratio" error="Split ratio is required." />');

    expect($html)
        ->toContain('Split ratio is required.')
        ->toContain('id="ratio-hint"')
        ->toContain('role="alert"')
        ->toContain('aria-describedby="ratio-hint"');
});
