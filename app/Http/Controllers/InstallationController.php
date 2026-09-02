<?php

namespace App\Http\Controllers;

use App\Http\Requests\InstallApplicationRequest;
use App\Models\ApplicationInstance;
use App\Models\User;
use App\Services\CountryCatalog;
use App\Services\InstanceContext;
use App\Services\PresentationModuleService;
use Database\Seeders\ApplicationRolesAndPermissionsSeeder;
use Database\Seeders\DataSourceSeeder;
use Database\Seeders\DomainConceptSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\IchaCodeListSeeder;
use Database\Seeders\IndicatorContractPresetSeeder;
use Database\Seeders\PresentationModuleSeeder;
use Database\Seeders\ReportingPeriodSeeder;
use Database\Seeders\SourceIngestionPipelineSeeder;
use Database\Seeders\SourceOwnerTypeSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class InstallationController extends Controller
{
    public function __construct(
        private readonly InstanceContext $instanceContext,
        private readonly ApplicationRolesAndPermissionsSeeder $rolesSeeder,
        private readonly SourceOwnerTypeSeeder $ownerTypeSeeder,
        private readonly DataSourceSeeder $dataSourceSeeder,
        private readonly IchaCodeListSeeder $ichaCodeListSeeder,
        private readonly DomainConceptSeeder $domainConceptSeeder,
        private readonly GeographySeeder $geographySeeder,
        private readonly ReportingPeriodSeeder $reportingPeriodSeeder,
        private readonly IndicatorContractPresetSeeder $indicatorPresetSeeder,
        private readonly SourceIngestionPipelineSeeder $pipelineSeeder,
        private readonly PresentationModuleSeeder $presentationModuleSeeder,
        private readonly PresentationModuleService $presentationModuleService,
    ) {}

    public function create(): View|RedirectResponse
    {
        if ($this->instanceContext->isConfigured() || User::query()->exists()) {
            abort(404);
        }

        return view('installation.create', [
            'countries' => CountryCatalog::all(),
            'timezones' => timezone_identifiers_list(),
        ]);
    }

    public function store(InstallApplicationRequest $request): RedirectResponse
    {
        abort_if($this->instanceContext->isConfigured() || User::query()->exists(), 404);

        $instance = DB::transaction(function () use ($request): ApplicationInstance {
            if (ApplicationInstance::query()->lockForUpdate()->exists() || User::query()->lockForUpdate()->exists()) {
                abort(404);
            }

            $countryCode = $request->validated('country_code');
            $instance = ApplicationInstance::create([
                'instance_id' => (string) str()->uuid(),
                'country_code' => $countryCode,
                'instance_name' => $request->validated('instance_name') ?: CountryCatalog::name($countryCode).' Health Financing Data Hub',
                'default_locale' => $request->validated('default_locale'),
                'timezone' => $request->validated('timezone'),
                'currency_code' => $request->validated('currency_code') ?: CountryCatalog::currency($countryCode),
                'fiscal_year_start_month' => $request->validated('fiscal_year_start_month'),
                'installed_at' => now(),
            ]);

            $this->callSharedSeeders();

            $administrator = User::create([
                'name' => $request->validated('name'),
                'email' => $request->validated('email'),
                'password' => $request->validated('password'),
                'country_code' => $countryCode,
                'email_verified_at' => now(),
            ]);
            $administrator->assignRole('administrator');
            $this->pipelineSeeder->run($administrator);

            return $instance;
        }, attempts: 3);

        $this->instanceContext->hydrateConfig();
        Auth::loginUsingId(User::query()->where('email', $request->validated('email'))->value('id'));

        return redirect()->route('dashboard')->with('status', 'Installation complete. Configure your country data sources from Administration.');
    }

    private function callSharedSeeders(): void
    {
        $this->rolesSeeder->run();
        $this->ownerTypeSeeder->run();
        $this->dataSourceSeeder->run();
        $this->ichaCodeListSeeder->run();
        $this->domainConceptSeeder->run();
        $this->reportingPeriodSeeder->run();
        $this->geographySeeder->run();
        $this->indicatorPresetSeeder->run();
        $this->presentationModuleSeeder->run($this->presentationModuleService);
    }
}
