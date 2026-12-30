<?php

namespace App\View\Components\Layout;

use App\Models\DataSource;
use App\Models\DomainConcept;
use App\Models\Geography;
use App\Models\ReportingPeriod;
use App\Models\ShaAccount;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceOwner;
use App\Models\SourceOwnerType;
use App\Models\SourceSubmission;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Component;
use Illuminate\View\View;

class Sidebar extends Component
{
    /** @var array<int, array{label: string, items: array<int, array<string, mixed>>}> */
    public readonly array $modules;

    /** @var array<int, array{label: string, section: string, icon: string, children: array<int, array<string, mixed>>}> */
    public readonly array $systemGroups;

    public function __construct()
    {
        $this->modules = $this->decorateModules($this->modules());
        $this->systemGroups = $this->decorateGroups($this->systemGroups());
    }

    /** @return array<int, array{label: string, items: array<int, array<string, mixed>>}> */
    private function modules(): array
    {
        return array_values(array_filter([
            [
                'label' => 'Data lake',
                'items' => array_filter([
                    $this->child('Collected datasets', 'warehouse.datasets.index', activeRoutes: ['warehouse.datasets.index', 'warehouse.datasets.show'], visible: Gate::allows('viewAny', SourceSubmission::class)) + ['icon' => 'warehouse'],
                ], $this->visibleItem(...)),
            ],
            [
                'label' => 'Data processing',
                'items' => [
                    $this->child('Built-in pipelines', 'processing.pipelines.index', activeRoutes: ['processing.pipelines.index', 'processing.pass-through.index', 'processing.pass-through.show', 'processing.tabular.index', 'processing.tabular.start', 'processing.tabular.show', 'processing.geography.index', 'processing.geography.start', 'processing.geography.show', 'processing.hapt.index', 'processing.hapt.start', 'processing.hapt.show']) + ['icon' => 'sources'],
                    $this->child('Custom workflows', 'processing.workflows.index', activeRoutes: ['processing.workflows.index', 'processing.workflows.create', 'processing.workflows.show', 'processing.workflows.mappings.index', 'processing.workflows.mappings.create', 'processing.workflows.start', 'processing.runs.show']) + ['icon' => 'sources'],
                ],
            ],
            [
                'label' => 'Data warehouse',
                'items' => array_filter([
                    $this->child('Catalogue', 'exchange.datasets.index', activeRoutes: ['exchange.datasets.index', 'exchange.datasets.show'], visible: Gate::allows('view:exchange-datasets')) + ['icon' => 'sources'],
                ], $this->visibleItem(...)),
            ],
            [
                'label' => 'Applications',
                'items' => array_filter([
                    $this->group('NHA', 'applications-nha', 'accounts', [
                        $this->child('Dashboard', 'applications.nha.dashboard'),
                        $this->child('Tables', 'applications.nha.tables', activeRoutes: ['applications.nha.tables', 'workspace.sha.accounts.create']),
                    ]) + ['visible' => Gate::allows('viewAny', ShaAccount::class)],
                ], $this->visibleItem(...)),
            ],
        ], fn (array $module): bool => $module['items'] !== []));
    }

    /** @return array<int, array{label: string, section: string, icon: string, children: array<int, array<string, mixed>>}> */
    private function systemGroups(): array
    {
        return array_values(array_filter([
            $this->group('Access control', 'system-access', 'governance', [
                $this->child('Users', 'administration.users', visible: Gate::allows('manage:roles')),
                $this->child('Roles', 'administration.roles', visible: Gate::allows('manage:roles')),
                $this->child('Authorization & audit', 'administration.authorization', visible: Gate::allows('manage:roles')),
            ]),
            $this->group('Reference catalogues', 'system-reference-catalogues', 'settings', [
                $this->child('Domain concepts', 'administration.domain-concepts', visible: Gate::allows('viewAny', DomainConcept::class)),
                $this->child('Geographies', 'administration.geographies', visible: Gate::allows('viewAny', Geography::class)),
                $this->child('Reporting periods', 'administration.reporting-periods', visible: Gate::allows('viewAny', ReportingPeriod::class)),
                $this->child('Accounting rounds', 'workspace.sha.rounds', visible: Gate::allows('manage:accounting-rounds')),
                $this->child('Provider types', 'administration.data-provider-types', visible: Gate::allows('viewAny', SourceOwnerType::class)),
            ]),
            $this->group('Settings', 'system-settings', 'settings', [
                $this->child('Display settings', 'administration.settings', visible: Gate::allows('manage:roles')),
            ]),
            $this->group('Sources', 'system-sources-ingestion', 'sources', [
                $this->child('Providers', 'administration.data-providers', visible: Gate::allows('viewAny', SourceOwner::class)),
                $this->child('Source systems', 'administration.data-sources', visible: Gate::allows('viewAny', DataSource::class)),
                $this->child('Authorization grants', 'administration.authorization-grants', activeRoutes: ['administration.authorization-grants', 'administration.authorization-grants.create'], visible: Gate::allows('viewAny', SourceAuthorizationGrant::class)),
                $this->child('Ingestion pipelines', 'administration.ingestion-pipelines', activeRoutes: ['administration.ingestion-pipelines', 'administration.ingestion-pipelines.create'], visible: Gate::allows('viewAny', SourceIngestionPipeline::class)),
            ]),
        ], fn (array $group): bool => $group['children'] !== []));
    }

    /** @param array<string, string> $params @param array<int, string>|null $activeRoutes */
    private function child(string $label, string $route, ?array $params = null, ?array $activeRoutes = null, bool $visible = true): array
    {
        return ['label' => $label, 'route' => $route, 'params' => $params ?? [], 'active_routes' => $activeRoutes ?? [$route], 'visible' => $visible];
    }

    /** @param array<int, array<string, mixed>> $children */
    private function group(string $label, string $section, string $icon, array $children): array
    {
        return ['label' => $label, 'section' => $section, 'icon' => $icon, 'children' => array_values(array_filter($children, $this->visibleItem(...)))];
    }

    private function visibleItem(array $item): bool
    {
        return ($item['visible'] ?? true) && (! isset($item['children']) || $item['children'] !== []);
    }

    /** @param array<int, array{label: string, items: array<int, array<string, mixed>>}> $modules @return array<int, array{label: string, items: array<int, array<string, mixed>>}> */
    private function decorateModules(array $modules): array
    {
        return array_map(function (array $module): array {
            $module['items'] = array_map(fn (array $item): array => ($item['unavailable'] ?? false) ? $item : (isset($item['children']) ? $this->decorateGroups([$item])[0] : $this->decorateChild($item)), $module['items']);

            return $module;
        }, $modules);
    }

    /** @param array<int, array{label: string, section: string, icon: string, children: array<int, array<string, mixed>>}> $groups @return array<int, array<string, mixed>> */
    private function decorateGroups(array $groups): array
    {
        return array_map(function (array $group): array {
            $group['children'] = array_map(fn (array $child): array => $this->decorateChild($child), $group['children']);
            $group['active'] = collect($group['children'])->contains('active', true);
            $group['active_paths'] = collect($group['children'])
                ->flatMap(fn (array $child): array => $child['active_paths'])
                ->unique()
                ->values()
                ->all();

            return $group;
        }, $groups);
    }

    /** @param array<string, mixed> $child @return array<string, mixed> */
    private function decorateChild(array $child): array
    {
        $activeRoutes = $child['active_routes'] ?? [$child['route']];
        $params = $child['params'] ?? [];
        $activeRoute = collect($activeRoutes)->first(fn (string $route): bool => request()->routeIs($route));
        $child['active'] = $activeRoute !== null
            && ($activeRoute !== $child['route'] || $this->routeParametersMatch($params));
        $child['url'] = route($child['route'], $params, false);
        $child['active_paths'] = array_values(array_unique(array_filter(array_map(
            function (string $route) use ($child, $params): ?string {
                try {
                    return route($route, $route === $child['route'] ? $params : [], false);
                } catch (UrlGenerationException) {
                    $uri = app('router')->getRoutes()->getByName($route)?->uri();

                    return $uri === null ? null : '/'.preg_replace('/\{[^}]+\}/', '*', ltrim($uri, '/'));
                }
            },
            $activeRoutes,
        ))));

        return $child;
    }

    /** @param array<string, string> $params */
    private function routeParametersMatch(array $params): bool
    {
        $parameter = array_key_first($params);

        return $parameter === null || request()->route($parameter) === $params[$parameter];
    }

    public function render(): View
    {
        return view('components.layout.sidebar');
    }
}
