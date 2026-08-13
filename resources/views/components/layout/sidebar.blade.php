@php
    $modules = [
        [
            'label' => 'Data Ingestion',
            'items' => [
                ['label' => 'Sources', 'route' => 'sources.index', 'section' => 'sources', 'icon' => 'sources', 'children' => [
                    ['label' => 'Source catalogue', 'route' => 'sources.index'],
                    ['label' => 'Authorization grants', 'route' => 'sources.authorization'],
                    ['label' => 'Source decisions', 'route' => 'sources.decisions'],
                ]],
                ['label' => 'Cross-walks', 'route' => 'sources.crosswalks', 'section' => 'cross-walks', 'icon' => 'crosswalks', 'children' => [
                    ['label' => 'Mapping workspace', 'route' => 'sources.crosswalks.view', 'params' => ['crosswalkView' => 'mapping-workspace']],
                    ['label' => 'Review queue', 'route' => 'sources.crosswalks.view', 'params' => ['crosswalkView' => 'review-queue']],
                    ['label' => 'Approved mappings', 'route' => 'sources.crosswalks.view', 'params' => ['crosswalkView' => 'approved-mappings']],
                    ['label' => 'Retired mappings', 'route' => 'sources.crosswalks.view', 'params' => ['crosswalkView' => 'retired-mappings']],
                    ['label' => 'Mapping history', 'route' => 'sources.crosswalks.view', 'params' => ['crosswalkView' => 'mapping-history']],
                ]],
            ],
        ],
        [
            'label' => 'Health Accounts Engine',
            'items' => [
                ['label' => 'Statistical Accounts', 'route' => 'sha.accounts', 'section' => 'statistical-accounts', 'icon' => 'accounts', 'children' => [
                    ['label' => 'SHA accounts', 'route' => 'sha.accounts.view', 'params' => ['shaView' => 'sha-accounts']],
                    ['label' => 'Account releases', 'route' => 'sha.accounts.view', 'params' => ['shaView' => 'account-releases']],
                    ['label' => 'Reconciliation checks', 'route' => 'sha.accounts.view', 'params' => ['shaView' => 'reconciliation-checks']],
                    ['label' => 'Balancing adjustments', 'route' => 'sha.accounts.view', 'params' => ['shaView' => 'balancing-adjustments']],
                    ['label' => 'Methodological notes', 'route' => 'sha.accounts.view', 'params' => ['shaView' => 'methodological-notes']],
                ]],
            ],
        ],
        [
            'label' => 'Analytics & Publication',
            'items' => [
                ['label' => 'Scorecard', 'route' => 'scorecard.index', 'section' => 'scorecard', 'icon' => 'scorecard', 'children' => [
                    ['label' => 'Published view', 'route' => 'scorecard.view', 'params' => ['scorecardView' => 'published']],
                    ['label' => 'Review view', 'route' => 'scorecard.view', 'params' => ['scorecardView' => 'review']],
                    ['label' => 'Working view', 'route' => 'scorecard.view', 'params' => ['scorecardView' => 'working']],
                    ['label' => 'Release history', 'route' => 'scorecard.view', 'params' => ['scorecardView' => 'history']],
                ]],
                ['label' => 'Indicators', 'route' => 'analytics.indicators', 'section' => 'indicators', 'icon' => 'indicators', 'children' => [
                    ['label' => 'Indicator catalogue', 'route' => 'analytics.indicators.view', 'params' => ['indicatorView' => 'catalogue']],
                    ['label' => 'Contract versions', 'route' => 'analytics.indicators.view', 'params' => ['indicatorView' => 'contracts']],
                    ['label' => 'Reference inputs', 'route' => 'analytics.indicators.view', 'params' => ['indicatorView' => 'reference-inputs']],
                    ['label' => 'Review queue', 'route' => 'analytics.indicators.view', 'params' => ['indicatorView' => 'review-queue']],
                    ['label' => 'Approved contracts', 'route' => 'analytics.indicators.view', 'params' => ['indicatorView' => 'approved-contracts']],
                    ['label' => 'Derived results', 'route' => 'analytics.indicators.view', 'params' => ['indicatorView' => 'derived-results']],
                    ['label' => 'Domain gaps and limitations', 'route' => 'analytics.indicators.view', 'params' => ['indicatorView' => 'domain-gaps']],
                ]],
                ['label' => 'Releases', 'route' => 'releases.index', 'section' => 'releases', 'icon' => 'releases', 'children' => [
                    ['label' => 'Release catalogue', 'route' => 'releases.view', 'params' => ['releaseView' => 'catalogue']],
                    ['label' => 'Current statistical release package', 'route' => 'releases.view', 'params' => ['releaseView' => 'current-package']],
                    ['label' => 'Draft packages', 'route' => 'releases.view', 'params' => ['releaseView' => 'draft-packages']],
                    ['label' => 'Packages under review', 'route' => 'releases.view', 'params' => ['releaseView' => 'review-queue']],
                    ['label' => 'Release manifests', 'route' => 'releases.view', 'params' => ['releaseView' => 'release-manifests']],
                ]],
                ['label' => 'Governance', 'section' => 'governance', 'icon' => 'governance', 'children' => [
                    ['label' => 'Review tasks', 'section' => 'governance'],
                    ['label' => 'Disclosure clearances', 'route' => 'governance.disclosure-clearances'],
                    ['label' => 'Quality assessments', 'section' => 'governance'],
                    ['label' => 'Approval history', 'section' => 'governance'],
                    ['label' => 'Audit history', 'section' => 'governance'],
                    ['label' => 'Role and access management', 'section' => 'governance'],
                ]],
            ],
        ],
        [
            'label' => 'Simulator',
            'items' => [
                ['label' => 'Scenario workspace', 'route' => 'simulator.index', 'section' => 'simulator', 'icon' => 'simulator', 'children' => [
                    ['label' => 'Approved baselines', 'route' => 'simulator.view', 'params' => ['simulatorView' => 'baselines']],
                    ['label' => 'Scenario runs', 'route' => 'simulator.view', 'params' => ['simulatorView' => 'runs']],
                    ['label' => 'Run status', 'route' => 'simulator.view', 'params' => ['simulatorView' => 'status']],
                    ['label' => 'Modeled results', 'route' => 'simulator.view', 'params' => ['simulatorView' => 'results']],
                ]],
            ],
        ],
    ];
@endphp

<aside class="flex h-full w-72 shrink-0 flex-col border-r border-border bg-surface" aria-label="Primary navigation">
    <div class="flex h-16 items-center border-b border-border px-6">
        <a href="{{ route('dashboard') }}" class="flex items-center gap-3" aria-label="Health Financing Data Hub home">
            <x-application-mark class="size-8" />
            <span class="text-sm font-semibold leading-tight tracking-tight text-foreground">Health Financing<br><span class="font-normal text-muted">Data Hub</span></span>
        </a>
    </div>
    <div class="flex-1 overflow-y-auto px-3 py-5">
        <p class="px-3 pb-2 text-[10px] font-bold uppercase tracking-[0.16em] text-muted">Overview</p>
        <nav>
            <a href="{{ route('dashboard') }}" @class(['mb-5 flex items-center gap-3 rounded-md px-3 py-2 text-sm font-medium transition-colors', 'bg-primary-soft text-primary-strong' => request()->routeIs('dashboard'), 'text-muted hover:bg-surface-muted hover:text-foreground' => ! request()->routeIs('dashboard')])>
                <x-ui.icon name="home" size="4.5" />Home
            </a>
            @foreach ($modules as $module)
                <section class="mb-5 last:mb-0" aria-labelledby="module-{{ str()->slug($module['label']) }}">
                    <div class="mb-2 px-3 text-[10px] font-bold uppercase tracking-[0.14em] text-muted" id="module-{{ str()->slug($module['label']) }}">
                        <span>{{ $module['label'] }}</span>
                    </div>
                    <div class="space-y-1 border-l border-border/80 pl-2">
                    @foreach ($module['items'] as $item)
                @if (isset($item['route']) && ! isset($item['children']))
                    <a href="{{ route($item['route']) }}" @class(['flex items-center gap-3 rounded-md px-3 py-2 text-sm font-medium transition-colors', 'bg-primary-soft text-primary-strong' => request()->routeIs($item['route']), 'text-muted hover:bg-surface-muted hover:text-foreground' => ! request()->routeIs($item['route'])])>
                        <x-ui.icon :name="$item['icon']" size="4.5" />{{ $item['label'] }}
                    </a>
                @else
                    @php
                        $childRouteActive = collect($item['children'])->contains(function (array|string $child): bool {
                            if (! is_array($child) || ! isset($child['route']) || ! request()->routeIs($child['route'])) {
                                return false;
                            }
                            $parameter = array_key_first($child['params'] ?? []);

                            return $parameter === null || request()->route($parameter) === $child['params'][$parameter];
                        });
                        $sectionActive = (isset($item['route']) && request()->routeIs($item['route'])) || $childRouteActive || (isset($item['section']) && request()->routeIs('hub.placeholder') && request()->route('section') === $item['section']);
                    @endphp
                    <div x-data="{ expanded: {{ ($sectionActive || $item['section'] === 'scorecard') ? 'true' : 'false' }} }" class="space-y-1">
                        <div @class(['flex items-center rounded-md text-sm font-medium transition-colors', 'bg-primary-soft text-primary-strong' => $sectionActive, 'text-muted hover:bg-surface-muted hover:text-foreground' => ! $sectionActive])>
                            <a href="{{ isset($item['route']) ? route($item['route']) : route('hub.placeholder', $item['section']) }}" class="flex min-w-0 flex-1 items-center gap-3 px-3 py-2">
                                <x-ui.icon :name="$item['icon']" size="4.5" />
                                <span class="truncate">{{ $item['label'] }}</span>
                            </a>
                            <button type="button" class="mr-1 rounded p-1.5 hover:bg-black/5" @click="expanded = ! expanded" :aria-expanded="expanded.toString()" aria-controls="sidebar-{{ $item['section'] }}-children" aria-label="Toggle {{ $item['label'] }} submenu">
                                <x-ui.icon name="chevron-down" size="4" class="transition-transform duration-200" x-bind:class="{ 'rotate-180': expanded }" />
                            </button>
                        </div>
                        <div id="sidebar-{{ $item['section'] }}-children" x-cloak x-show="expanded" x-transition.opacity class="ml-7 space-y-0.5 border-l border-border pl-3">
                            @foreach ($item['children'] as $child)
                                @php
                                    $childLabel = is_array($child) ? $child['label'] : $child;
                                    $childRoute = is_array($child) && isset($child['route']) ? route($child['route'], $child['params'] ?? []) : route('hub.placeholder', $item['section']).'?view='.str()->slug($childLabel);
                                    $childParameter = is_array($child) ? array_key_first($child['params'] ?? []) : null;
                                    $childActive = is_array($child) && isset($child['route'])
                                        ? request()->routeIs($child['route']) && ($childParameter === null || request()->route($childParameter) === $child['params'][$childParameter])
                                        : request()->routeIs($item['route'] ?? '') && request()->query('view', 'mapping-workspace') === str()->slug($childLabel);
                                @endphp
                                <a href="{{ $childRoute }}" @class(['block rounded px-3 py-1.5 text-xs transition-colors', 'bg-primary-soft font-semibold text-primary-strong' => $childActive, 'text-muted hover:bg-surface-muted hover:text-foreground' => ! $childActive])>{{ $childLabel }}</a>
                            @endforeach
                        </div>
                    </div>
                @endif
                    @endforeach
                    </div>
                </section>
            @endforeach
        </nav>
        <div class="my-5 border-t border-border"></div>
        <p class="px-3 pb-2 text-[10px] font-bold uppercase tracking-[0.16em] text-muted">System</p>
        <a href="{{ route('administration.roles') }}" class="flex items-center gap-3 rounded-md px-3 py-2 text-sm font-medium text-muted transition-colors hover:bg-surface-muted hover:text-foreground"><x-ui.icon name="settings" size="4.5" />Administration</a>
    </div>
    <div class="border-t border-border px-6 py-4 text-xs text-muted">
        <p class="font-medium text-foreground">Data governance workspace</p>
        <p class="mt-1">Release cycle 2026.2</p>
    </div>
</aside>
