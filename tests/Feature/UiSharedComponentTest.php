<?php

use App\Models\User;
use Symfony\Component\Finder\Finder;

it('renders x-data.empty-row as a full empty state inside a spanned table row', function () {
    $html = (string) $this->blade('<x-data.empty-row :colspan="5" title="No records yet" description="Records will appear here." icon="releases" />');

    expect($html)->toContain('<tr><td colspan="5"')
        ->toContain('No records yet')
        ->toContain('Records will appear here.')
        ->toContain('M6 3h9l3 3v15H6z')
        ->toContain('border-dashed');
});

it('renders the action menu with an accessible teleported menu trigger', function () {
    $html = (string) $this->blade('<x-ui.action-menu><button role="menuitem">Archive</button></x-ui.action-menu>');

    expect($html)
        ->toContain('aria-haspopup="menu"')
        ->toContain('aria-expanded="open.toString()"')
        ->toContain('aria-controls="action-menu-')
        ->toContain('role="menu"')
        ->toContain('x-teleport="body"')
        ->toContain('ArrowDown')
        ->toContain('keydown.arrow-up')
        ->toContain('<circle cx="5" cy="12"');
});

it('renders controlled tag selectors with grouped options', function () {
    $html = (string) $this->blade('<x-ui.tag-select id="concepts" label="Domain concepts" property="concepts" :groups="[\'Financing system\' => [[\'value\' => \'financing\', \'label\' => \'Financing\']]]" required />');

    expect($html)
        ->toContain('aria-haspopup="listbox"')
        ->toContain('aria-multiselectable="true"')
        ->toContain('aria-label="Open domain concepts options"')
        ->toContain('x-on:click="open = true"')
        ->toContain('x-on:click.stop="open = ! open"')
        ->toContain('min-h-10')
        ->toContain('py-1.5')
        ->toContain('ml-auto')
        ->toContain('Financing system')
        ->toContain('class="pl-4"')
        ->not->toContain('Select domain concepts')
        ->not->toContain('Add domain concepts')
        ->toContain('Remove ');
});

it('keeps shared modal backdrops flush with the viewport', function () {
    $html = (string) $this->blade('<x-ui.modal title="Confirm">Content</x-ui.modal>');

    expect($html)->toContain('class="fixed !mt-0 inset-0');
});

it('supports a wider shared modal size', function () {
    $html = (string) $this->blade('<x-ui.modal size="3xl" title="Edit rule">Content</x-ui.modal>');

    expect($html)->toContain('sm:max-w-3xl');
});

it('renders compact buttons as non-wrapping controls', function () {
    $html = (string) $this->blade('<x-ui.button size="compact">Edit</x-ui.button>');

    expect($html)->toContain('whitespace-nowrap')->toContain('min-h-8');
});

it('renders workflow buttons with the semantic info variant', function () {
    $html = (string) $this->blade('<x-ui.button variant="info">Continue workflow</x-ui.button>');

    expect($html)->toContain('bg-info')->toContain('border-info')->toContain('Continue workflow');
});

it('renders the shared back-button icon as a left arrow', function () {
    $html = (string) $this->blade('<x-ui.icon name="arrow-left" size="4" />');

    expect($html)->toContain('<path d="M20 12H4m7 7-7-7 7-7"/>');
});

it('keeps desktop table actions narrow and avoids wrapping button clusters', function () {
    $files = [
        'administration/authorization-grants/⚡index.blade.php',
        'administration/data-provider-types/⚡index.blade.php',
        'analytics/releases/packages/⚡index.blade.php',
        'data-ingestion/sources/submissions/⚡index.blade.php',
        'governance/disclosure-clearances/⚡index.blade.php',
        'governance/access/roles/catalogue/⚡index.blade.php',
        'analytics/indicators/contracts/⚡index.blade.php',
    ];

    foreach ($files as $relativePath) {
        $contents = file_get_contents(resource_path('views/pages/'.$relativePath)) ?: '';

        expect($contents)->not->toMatch('/<td[^>]*>\s*<div class="flex flex-wrap gap-2">/');
    }
});

it('keeps source decision draft actions in the normal document flow', function () {
    $contents = file_get_contents(resource_path('views/pages/data-ingestion/sources/decisions/⚡index.blade.php')) ?: '';

    expect($contents)
        ->toContain('variant="info"')
        ->not->toContain('sm:-mt-10')
        ->not->toContain('sm:mr-36');
});

it('forwards an optional icon from x-data.empty-row to x-ui.empty-state', function () {
    $html = (string) $this->blade('<x-data.empty-row :colspan="2" title="No releases" icon="releases" />');

    expect($html)->toContain('M6 3h9l3 3v15H6z');
});

it('renders the default icon in x-ui.empty-state and honors an explicit icon', function () {
    $default = (string) $this->blade('<x-ui.empty-state title="Empty" />');
    $custom = (string) $this->blade('<x-ui.empty-state title="Empty" icon="releases" />');

    expect($default)->toContain('<ellipse cx="12" cy="5"')
        ->and($custom)->toContain('M6 3h9l3 3v15H6z');
});

it('renders the design-system data table with the muted teal header and uppercase titles', function () {
    $this->actingAs(User::factory()->create());

    $html = (string) $this->view('design-system');

    expect($html)->toContain('bg-surface-muted')
        ->toContain('text-muted')
        ->toContain('uppercase')
        ->toContain('x-data.empty-row');
});

it('renders the shared data table shell with its border, radius, and scroll container', function () {
    $html = (string) $this->blade('<x-data.table><table><tbody><tr><td>Cell</td></tr></tbody></table></x-data.table>');

    expect($html)->toContain('rounded-panel')
        ->toContain('border border-border')
        ->toContain('overflow-x-auto')
        ->toContain('Cell');
});

it('keeps the sidebar scrollbar hidden until the container is interacted with', function () {
    $contents = file_get_contents(resource_path('css/app.css')) ?: '';

    expect($contents)
        ->toContain('scrollbar-color: transparent transparent;')
        ->toContain('.sidebar-scrollbar:hover,')
        ->toContain('.sidebar-scrollbar:focus-within {')
        ->toContain('background-color: transparent;')
        ->toContain('.sidebar-scrollbar:hover::-webkit-scrollbar-thumb,');
});

it('keeps page templates from stripping the shared table shell or panel padding contract', function () {
    $offenders = [];

    $files = (new Finder)->files()->name('*.blade.php')->in(resource_path('views/pages'));

    foreach ($files as $file) {
        $contents = file_get_contents($file->getPathname()) ?: '';
        if (str_contains($contents, 'rounded-none border-0') || str_contains($contents, 'padding="false"')) {
            $offenders[] = $file->getRelativePathname();
        }
    }

    expect($offenders)->toBe([]);
});

it('uses one standalone empty state for responsive table and card collections', function () {
    $collections = [
        'administration/data-provider-types/⚡index.blade.php' => 'types',
        'administration/data-providers/⚡index.blade.php' => 'owners',
        'administration/data-sources/⚡index.blade.php' => 'sources',
        'administration/authorization-grants/⚡index.blade.php' => 'grants',
        'analytics/releases/packages/⚡index.blade.php' => 'packages',
    ];

    foreach ($collections as $relativePath => $collection) {
        $contents = file_get_contents(resource_path('views/pages/'.$relativePath));

        expect($contents)->toContain('@if ($this->'.$collection.'->isEmpty())')
            ->toContain('<x-ui.empty-state')
            ->not->toContain('@empty<x-ui.empty-state')
            ->not->toContain('@empty\n                <x-ui.empty-state');
    }
});

it('uses the shared search input for administration search controls', function () {
    $searchPages = [
        'administration/data-providers/⚡index.blade.php' => 'provider-search',
        'administration/data-provider-types/⚡index.blade.php' => 'provider-type-search',
        'administration/data-sources/⚡index.blade.php' => 'source-search',
        'administration/authorization-grants/⚡index.blade.php' => 'grant-search',
    ];

    foreach ($searchPages as $relativePath => $id) {
        $contents = file_get_contents(resource_path('views/pages/'.$relativePath)) ?: '';

        expect($contents)->toContain('<x-data.search-input id="'.$id.'"')
            ->not->toContain('<x-ui.input id="'.$id.'"');
    }
});

it('requires contextual icons and descriptions for page-level empty states', function () {
    $offenders = [];

    $files = (new Finder)->files()->name('*.blade.php')->in(resource_path('views/pages'));
    $files = collect($files)->push(new SplFileInfo(resource_path('views/pages/dashboard/⚡index.blade.php')))->push(new SplFileInfo(resource_path('views/placeholder.blade.php')));

    foreach ($files as $file) {
        $contents = file_get_contents($file->getPathname()) ?: '';
        $contents = preg_replace('/\{\{.*?\}\}/s', '', $contents) ?? $contents;

        preg_match_all('/<x-ui\.empty-state\\b([^>]*)>/', $contents, $matches);
        foreach ($matches[1] as $attributes) {
            if (! preg_match('/(?:^|\\s)(?::)?icon\\s*=/', $attributes) || ! preg_match('/(?:^|\\s)(?::)?description\\s*=/', $attributes)) {
                $offenders[] = $file->getFilename();
            }
        }

        preg_match_all('/<x-data\.empty-row\\b([^>]*)>/', $contents, $rowMatches);
        foreach ($rowMatches[1] as $attributes) {
            if (! preg_match('/(?:^|\\s)(?::)?icon\\s*=/', $attributes) || ! preg_match('/(?:^|\\s)(?::)?description\\s*=/', $attributes)) {
                $offenders[] = $file->getFilename();
            }
        }
    }

    expect($offenders)->toBe([]);
});
