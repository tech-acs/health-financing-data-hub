<?php

namespace App\Services;

use App\Enums\PresentationAccessLevel;
use App\Enums\PresentationModule;
use App\Models\AuthorizationEvent;
use App\Models\PresentationModuleSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PresentationModuleService
{
    /** @return array<string, bool> */
    public function matrixViews(): array
    {
        return array_replace([
            'hc_hp' => true, 'hp_hf' => true, 'hc_hf' => true, 'fs_hf' => true,
            'fa_hf' => true, 'fp_hp' => true, 'age_hc' => true, 'sex_hc' => true,
            'ses_hc' => true, 'dis_hc' => true, 'hk_hp' => true,
        ], $this->setting(PresentationModule::MatrixTables)->matrix_views ?? []);
    }

    /** @return array<string, array{label: string, description: string, route: string, permission: string}> */
    public function definitions(): array
    {
        return [
            PresentationModule::ExecutivePolicyDashboard->value => ['label' => 'Policy Dashboard', 'description' => 'A visual summary of released health financing evidence for policy decisions.', 'route' => 'presentation.dashboard', 'permission' => 'view:executive-policy-dashboard'],
            PresentationModule::MatrixTables->value => ['label' => 'SHA Matrices', 'description' => 'Auditable SHA 2011 cross-tabulations for technical review.', 'route' => 'presentation.matrices', 'permission' => 'view:matrix-tables'],
            PresentationModule::IndicatorExplorer->value => ['label' => 'Indicators', 'description' => 'Explore released indicators across available periods and geographies.', 'route' => 'presentation.explorer', 'permission' => 'view:indicator-explorer'],
            PresentationModule::NationalReports->value => ['label' => 'Reports', 'description' => 'Publication-ready reports assembled from governed release evidence.', 'route' => 'presentation.reports', 'permission' => 'view:national-reports'],
        ];
    }

    public function ensureDefaults(): void
    {
        foreach ($this->definitions() as $module => $definition) {
            PresentationModuleSetting::query()->firstOrCreate(
                ['country_code' => config('health_financing.instance.country_code'), 'module' => $module],
                ['enabled' => true, 'access_level' => PresentationAccessLevel::Public, 'view_permission' => $definition['permission']],
            );
        }
    }

    public function setting(PresentationModule|string $module): PresentationModuleSetting
    {
        $this->ensureDefaults();
        $moduleValue = $module instanceof PresentationModule ? $module->value : $module;

        return PresentationModuleSetting::query()->where('module', $moduleValue)->firstOrFail();
    }

    public function canAccess(Request $request, PresentationModule|string $module): bool
    {
        $setting = $this->setting($module);
        if (! $setting->enabled) {
            abort(404);
        }
        if ($this->accessLevelValue($setting) === PresentationAccessLevel::Public->value) {
            return true;
        }

        if (! $request->user()) {
            return false;
        }
        $user = $request->user();
        if (! $user->hasVerifiedEmail()) {
            abort(403, 'Email verification is required to access this module.');
        }
        if ($user->country_code !== config('health_financing.instance.country_code')) {
            abort(403);
        }

        return Gate::forUser($user)->allows($setting->view_permission);
    }

    /** @param array<string, array{enabled: bool, access_level: string, matrix_views?: array<string, mixed>}> $changes */
    public function update(User $administrator, array $changes): void
    {
        Gate::forUser($administrator)->authorize('manage:presentation-modules');
        $definitions = $this->definitions();

        DB::transaction(function () use ($administrator, $changes, $definitions): void {
            foreach ($definitions as $module => $definition) {
                $setting = $this->setting($module);
                $enabled = (bool) ($changes[$module]['enabled'] ?? $setting->enabled);
                $accessLevel = PresentationAccessLevel::tryFrom((string) ($changes[$module]['access_level'] ?? $this->accessLevelValue($setting)));
                if ($accessLevel === null) {
                    throw new \InvalidArgumentException('The presentation access level is invalid.');
                }
                $matrixViews = $module === PresentationModule::MatrixTables->value && isset($changes[$module]['matrix_views']) ? $this->normalizeMatrixViews($changes[$module]['matrix_views']) : null;
                $before = ['enabled' => $setting->enabled, 'access_level' => $this->accessLevelValue($setting)];
                if ($matrixViews !== null) {
                    $before['matrix_views'] = $this->matrixViews();
                }
                $after = ['enabled' => $enabled, 'access_level' => $accessLevel->value];
                if ($matrixViews !== null) {
                    $after['matrix_views'] = $matrixViews;
                }
                if ($before === $after) {
                    continue;
                }
                $setting->update(['enabled' => $enabled, 'access_level' => $accessLevel, 'matrix_views' => $matrixViews ?? $setting->matrix_views, 'updated_by_user_id' => $administrator->id]);
                AuthorizationEvent::create([
                    'event_type' => 'presentation_module_updated',
                    'actor_user_id' => $administrator->id,
                    'country_code' => config('health_financing.instance.country_code'),
                    'role' => 'presentation-module',
                    'actions' => ['module' => $module, 'label' => $definition['label'], 'before' => $before, 'after' => $after],
                    'reason' => 'Presentation module access configuration changed.',
                ]);
            }
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function navigation(?User $user = null): array
    {
        $this->ensureDefaults();

        return collect($this->definitions())->map(function (array $definition, string $module): array {
            $setting = $this->setting($module);

            return [...$definition, 'module' => $module, 'enabled' => $setting->enabled, 'access_level' => $this->accessLevelValue($setting)];
        })->filter(function (array $item) use ($user): bool {
            if (! $item['enabled']) {
                return false;
            }

            if ($item['access_level'] === PresentationAccessLevel::Public->value) {
                return true;
            }

            return $user !== null
                && $user->hasVerifiedEmail()
                && $user->country_code === config('health_financing.instance.country_code')
                && Gate::forUser($user)->allows($item['permission']);
        })->values()->all();
    }

    private function accessLevelValue(PresentationModuleSetting $setting): string
    {
        return (string) $setting->getRawOriginal('access_level');
    }

    /** @param array<string, mixed> $views @return array<string, bool> */
    private function normalizeMatrixViews(array $views): array
    {
        return collect(['hc_hp', 'hp_hf', 'hc_hf', 'fs_hf', 'fa_hf', 'fp_hp', 'age_hc', 'sex_hc', 'ses_hc', 'dis_hc', 'hk_hp'])
            ->mapWithKeys(fn (string $view): array => [$view => (bool) ($views[$view] ?? false)])
            ->all();
    }
}
