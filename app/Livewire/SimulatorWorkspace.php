<?php

namespace App\Livewire;

use App\Models\SimulatorRun;
use App\Services\SimulatorRunService;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Livewire\Component;

class SimulatorWorkspace extends Component
{
    public string $view = 'baselines';

    public ?string $message = null;

    public ?int $baselinePackageId = null;

    public string $selectedCells = '';

    public string $externalInputs = '[]';

    public string $parameters = '{"scenario":"baseline","unit":"ETB"}';

    public string $modelVersion = 'model-v1';

    public string $calibrationVersion = 'calibration-v1';

    public string $horizon = '2025-2030';

    public string $contractVersion = 'simulator-contract-v1';

    public string $environment = 'testing';

    private SimulatorRunService $runService;

    public function mount(): void
    {
        $requestedView = (string) (request()->route('simulatorView') ?? request()->query('view', 'baselines'));
        $this->view = in_array($requestedView, ['baselines', 'runs', 'status', 'results'], true) ? $requestedView : 'baselines';
    }

    public function boot(SimulatorRunService $runService): void
    {
        $this->runService = $runService;
    }

    public function index(): void
    {
        $this->view = 'baselines';
        $this->message = null;
    }

    public function submit(): void
    {
        $externalInputs = json_decode($this->externalInputs, true);
        $parameters = json_decode($this->parameters, true);
        if (! is_array($externalInputs) || ! is_array($parameters)) {
            Validator::make([], ['bundle' => ['required']])->after(fn ($validator) => $validator->errors()->add('bundle', 'External inputs and parameters must be valid JSON objects or arrays.'))->validate();
        }

        $this->runService->submit(auth()->user(), [
            'baseline_package_id' => $this->baselinePackageId,
            'selected_cells' => collect(preg_split('/\r\n|\r|\n|,/', $this->selectedCells) ?: [])->map(fn (string $cell): string => trim($cell))->filter()->values()->all(),
            'external_inputs' => $externalInputs,
            'parameters' => $parameters,
            'model_version' => $this->modelVersion,
            'calibration_version' => $this->calibrationVersion,
            'horizon' => $this->horizon,
            'contract_version' => $this->contractVersion,
            'environment' => $this->environment,
        ]);
        $this->message = 'Scenario run queued with a pinned release baseline.';
        $this->view = 'runs';
    }

    public function cancel(int $runId): void
    {
        $run = SimulatorRun::query()->where('country_code', config('health_financing.instance.country_code'))->findOrFail($runId);
        $this->runService->cancel(auth()->user(), $run);
        $this->message = 'Scenario run cancelled.';
        $this->view = 'status';
    }

    public function render(): View
    {
        $this->authorize('viewAny', SimulatorRun::class);

        $results = $this->view === 'results' ? $this->runService->results(auth()->user()) : [];

        return view('livewire.simulator-workspace', [
            'baselines' => $this->runService->availableBaselines(auth()->user()),
            'runs' => $this->runService->runs(auth()->user()),
            'results' => $results,
        ]);
    }
}
