<?php

namespace App\Http\Controllers;

use App\Http\Requests\InstallApplicationRequest;
use App\Models\ApplicationInstance;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Services\CountryCatalog;
use App\Services\InstallationPrerequisiteService;
use App\Services\InstanceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class InstallationController extends Controller
{
    public function __construct(
        private readonly InstanceContext $instanceContext,
        private readonly InstallationPrerequisiteService $prerequisiteService,
    ) {}

    public function create(): View|RedirectResponse
    {
        if ($this->instanceContext->isConfigured() || User::query()->exists()) {
            abort(404);
        }

        return view('installation.create', [
            'countries' => CountryCatalog::all(),
            'timezones' => timezone_identifiers_list(),
            'missingPrerequisites' => $this->prerequisiteService->missing(),
        ]);
    }

    public function store(InstallApplicationRequest $request): RedirectResponse
    {
        abort_if($this->instanceContext->isConfigured() || User::query()->exists(), 404);

        $request->validated();

        if (($missingPrerequisites = $this->prerequisiteService->missing()) !== []) {
            return redirect()
                ->route('installation.create')
                ->withInput($request->except(['password', 'password_confirmation']))
                ->withErrors(['installation' => 'Required seed data is missing: '.implode(', ', $missingPrerequisites).'. Run php artisan db:seed, then reload this page.']);
        }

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

            $administrator = User::create([
                'name' => $request->validated('name'),
                'email' => $request->validated('email'),
                'password' => $request->validated('password'),
                'country_code' => $countryCode,
                'email_verified_at' => now(),
            ]);
            $administrator->assignRole('administrator');
            RoleAssignment::create([
                'user_id' => $administrator->id,
                'assigned_by_user_id' => $administrator->id,
                'country_code' => $countryCode,
                'role' => 'administrator',
                'actions' => null,
                'effective_from' => now(),
                'effective_until' => null,
                'reason' => 'Initial administrator assigned during application installation.',
            ]);

            return $instance;
        }, attempts: 3);

        $this->instanceContext->hydrateConfig();
        Auth::loginUsingId(User::query()->where('email', $request->validated('email'))->value('id'));

        return redirect()->route('dashboard')->with('status', 'Installation complete. Configure your country data sources from Administration.');
    }
}
