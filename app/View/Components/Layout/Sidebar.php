<?php

namespace App\View\Components\Layout;

use App\Models\AccountingRound;
use App\Models\DataSource;
use App\Models\DisclosureClearance;
use App\Models\DomainConcept;
use App\Models\Geography;
use App\Models\IndicatorContract;
use App\Models\ReportingPeriod;
use App\Models\ShaAccount;
use App\Models\SimulatorRun;
use App\Models\SourceAuthorizationGrant;
use App\Models\SourceDecision;
use App\Models\SourceIngestionPipeline;
use App\Models\SourceMappingRule;
use App\Models\SourceOwner;
use App\Models\SourceOwnerType;
use App\Models\SourceSubmission;
use App\Models\StatisticalReleasePackage;
use App\Services\CurrentReleaseService;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Component;
use Illuminate\View\View;

class Sidebar extends Component
{
    /** @var Collection<int, AccountingRound> */
    public readonly Collection $openAccountingRounds;

    public readonly ?StatisticalReleasePackage $latestPublishedRelease;

    public readonly bool $canViewReleasePackages;

    public readonly bool $canViewApprovalInbox;

    public readonly bool $canViewGovernanceAudit;

    /** @var array<int, array{label: string, items: array<int, array<string, mixed>>}> */
    public readonly array $modules;

    /** @var array<int, array{label: string, section: string, icon: string, children: array<int, array<string, mixed>>}> */
    public readonly array $systemGroups;

    public readonly bool $canManagePresentationModules;

    public function __construct(CurrentReleaseService $currentReleaseService)
    {
        $this->openAccountingRounds = AccountingRound::query()
            ->select(['id', 'name'])
            ->where('country_code', config('health_financing.instance.country_code'))
            ->where('status', 'OPEN')
            ->orderBy('name')
            ->get();
        $this->latestPublishedRelease = $currentReleaseService->latestPublishedForInstance();
        $this->canViewReleasePackages = Gate::allows('viewAny', StatisticalReleasePackage::class);
        $this->canViewApprovalInbox = Gate::allows('view:approval-inbox');
        $this->canViewGovernanceAudit = Gate::allows('view:governance-audit');
        $this->canManagePresentationModules = Gate::allows('manage:presentation-modules');
        $this->modules = $this->decorateModules($this->modules());
        $this->systemGroups = $this->decorateGroups($this->systemGroups());
    }

    /** @return array<int, array{label: string, items: array<int, array<string, mixed>>}> */
    private function modules(): array
    {
        return array_values(array_filter([
            [
                'label' => 'Data Warehouse',
                'items' => array_filter([
                    $this->item('Collected datasets', 'warehouse.datasets.index', 'warehouse', 'sources', [
                        $this->child('Series & editions', 'warehouse.datasets.index', activeRoutes: ['warehouse.datasets.index', 'warehouse.datasets.show']),
                    ], visible: Gate::allows('viewAny', SourceSubmission::class)),
                ], $this->visibleItem(...)),
            ],
            [
                'label' => 'Data Ingestion',
                'items' => array_filter([
                    $this->item('Sources', 'workspace.sources.index', 'sources', 'sources', [
                        $this->child('Source datasets', 'workspace.sources.index', activeRoutes: ['workspace.sources.index', 'workspace.sources.create']),
                        $this->child('Source-of-record decisions', 'workspace.sources.decisions', activeRoutes: ['workspace.sources.decisions', 'workspace.sources.decisions.create'], visible: Gate::allows('viewAny', SourceDecision::class)),
                    ], visible: Gate::allows('viewAny', SourceSubmission::class)),
                ], $this->visibleItem(...)),
            ],
            [
                'label' => 'Data Processing',
                'items' => [
                    $this->item('Processing workflows', 'processing.workflows.index', 'processing', 'sources', [
                        $this->child('Workflows & runs', 'processing.workflows.index', activeRoutes: ['processing.workflows.index', 'processing.runs.show']),
                    ]),
                ],
            ],
            [
                'label' => 'Data Exchange',
                'items' => array_filter([
                    $this->item('Exchange datasets', 'exchange.datasets.index', 'exchange', 'sources', [
                        $this->child('Catalogue', 'exchange.datasets.index', activeRoutes: ['exchange.datasets.index', 'exchange.datasets.show']),
                    ], visible: Gate::allows('view:exchange-datasets')),
                ], $this->visibleItem(...)),
            ],
            [
                'label' => 'Health Accounts Engine',
                'items' => array_filter([
                    $this->item('ICHA cross-walks', 'workspace.sources.crosswalks', 'cross-walks', 'crosswalks', [
                        $this->child('Dataset mapping', 'workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-workspace'], ['workspace.sources.crosswalks', 'workspace.sources.crosswalks.view']),
                        $this->child('Cross-walk rules', 'workspace.sources.crosswalks.view', ['crosswalkView' => 'rules'], ['workspace.sources.crosswalks.view', 'workspace.sources.crosswalks.create']),
                        $this->child('Mapping history', 'workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-history']),
                    ], visible: Gate::allows('viewAny', SourceMappingRule::class)),
                    $this->item('SHA', 'workspace.sha.accounts', 'statistical-accounts', 'accounts', [
                        $this->child('Accounting rounds', 'workspace.sha.rounds', visible: Gate::allows('manage:accounting-rounds')),
                        $this->child('SHA accounts', 'workspace.sha.accounts.view', ['shaView' => 'sha-accounts'], ['workspace.sha.accounts', 'workspace.sha.accounts.view', 'workspace.sha.accounts.create']),
                        $this->child('Reconciliation checks', 'workspace.sha.accounts.view', ['shaView' => 'reconciliation-checks']),
                        $this->child('Balancing adjustments', 'workspace.sha.accounts.view', ['shaView' => 'balancing-adjustments']),
                        $this->child('Release-ready accounts', 'workspace.sha.accounts.view', ['shaView' => 'account-releases']),
                    ], visible: Gate::allows('viewAny', ShaAccount::class)),
                ], $this->visibleItem(...)),
            ],
            [
                'label' => 'Analytics & Publication',
                'items' => array_filter([
                    $this->item('Indicators', 'workspace.analytics.indicators', 'indicators', 'indicators', [
                        $this->child('Indicator templates', 'workspace.analytics.indicators.view', ['indicatorView' => 'catalogue'], ['workspace.analytics.indicators', 'workspace.analytics.indicators.view']),
                        $this->child('Indicator contracts', 'workspace.analytics.indicators.view', ['indicatorView' => 'contracts'], ['workspace.analytics.indicators.view', 'workspace.analytics.indicators.contracts.create']),
                        $this->child('Derived indicators', 'workspace.analytics.indicators.view', ['indicatorView' => 'derived-results']),
                        $this->child('Reference inputs', 'workspace.analytics.indicators.view', ['indicatorView' => 'reference-inputs']),
                    ], visible: Gate::allows('viewAny', IndicatorContract::class)),
                    $this->item('Publication', null, 'publication', 'releases', [
                        $this->child('Disclosure clearances', 'workspace.governance.disclosure-clearances', visible: Gate::allows('viewAny', DisclosureClearance::class)),
                        $this->child('Release packages', 'workspace.releases.view', ['releaseView' => 'catalogue'], ['workspace.releases.index', 'workspace.releases.view', 'workspace.releases.create', 'workspace.release-outputs.package'], visible: $this->canViewReleasePackages),
                    ], visible: Gate::allows('viewAny', DisclosureClearance::class) || $this->canViewReleasePackages),
                ], $this->visibleItem(...)),
            ],
            [
                'label' => 'Simulator',
                'items' => array_filter([
                    $this->item('Scenarios', 'workspace.simulator.index', 'simulator', 'simulator', [
                        $this->child('Approved baselines', 'workspace.simulator.view', ['simulatorView' => 'baselines'], ['workspace.simulator.index', 'workspace.simulator.view']),
                        $this->child('Scenario runs', 'workspace.simulator.view', ['simulatorView' => 'runs'], ['workspace.simulator.view', 'workspace.simulator.runs.create']),
                        $this->child('Modeled results', 'workspace.simulator.view', ['simulatorView' => 'results']),
                    ], visible: Gate::allows('viewAny', SimulatorRun::class)),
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
            ]),
            $this->group('Sources & ingestion', 'system-sources-ingestion', 'sources', [
                $this->child('Provider types', 'administration.data-provider-types', visible: Gate::allows('viewAny', SourceOwnerType::class)),
                $this->child('Providers', 'administration.data-providers', visible: Gate::allows('viewAny', SourceOwner::class)),
                $this->child('Source systems', 'administration.data-sources', visible: Gate::allows('viewAny', DataSource::class)),
                $this->child('Ingestion pipelines', 'administration.ingestion-pipelines', activeRoutes: ['administration.ingestion-pipelines', 'administration.ingestion-pipelines.create'], visible: Gate::allows('viewAny', SourceIngestionPipeline::class)),
                $this->child('Source authorization grants', 'administration.authorization-grants', activeRoutes: ['administration.authorization-grants', 'administration.authorization-grants.create'], visible: Gate::allows('viewAny', SourceAuthorizationGrant::class)),
            ]),
            $this->group('Presentation & exports', 'system-presentation-exports', 'releases', [
                $this->child('Module access', 'administration.presentation-modules', visible: $this->canManagePresentationModules),
                $this->child('Featured release packages', 'administration.presentation-modules.featured-packages', visible: $this->canManagePresentationModules),
                $this->child('Executive dashboard KPIs', 'administration.presentation-modules.dashboard-kpis', visible: $this->canManagePresentationModules),
                $this->child('Report templates', 'administration.report-templates', visible: Gate::allows('manage:national-report-templates')),
                $this->child('SDMX mapping profiles', 'administration.sdmx-mapping-profiles', visible: Gate::allows('manage:sdmx-mapping-profiles')),
                $this->child('WHO GHED profiles', 'administration.ghed-export-profiles', visible: Gate::allows('manage:ghed-export-profiles')),
            ]),
        ], fn (array $group): bool => $group['children'] !== []));
    }

    /** @param array<int, array<string, mixed>> $children */
    private function item(string $label, ?string $route, string $section, string $icon, array $children, bool $visible = true): array
    {
        $children = array_values(array_filter($children, $this->visibleItem(...)));

        return compact('label', 'route', 'section', 'icon', 'children', 'visible');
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
            $module['items'] = array_map(fn (array $item): array => $this->decorateItem($item), $module['items']);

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

    /** @param array<string, mixed> $item @return array<string, mixed> */
    private function decorateItem(array $item): array
    {
        if (! isset($item['children'])) {
            return $item;
        }

        $item['children'] = array_map(fn (array $child): array => $this->decorateChild($child), $item['children']);
        $item['active'] = ($item['route'] !== null && request()->routeIs($item['route']))
            || collect($item['children'])->contains('active', true);
        $item['active_paths'] = collect($item['children'])
            ->flatMap(fn (array $child): array => $child['active_paths'])
            ->when($item['route'] !== null, fn ($paths) => $paths->push(route($item['route'], [], false)))
            ->unique()
            ->values()
            ->all();

        return $item;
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
