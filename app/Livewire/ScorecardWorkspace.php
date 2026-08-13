<?php

namespace App\Livewire;

use App\Services\ScorecardService;
use Illuminate\View\View;
use Livewire\Component;

class ScorecardWorkspace extends Component
{
    public string $view = 'published';

    private ScorecardService $scorecardService;

    public function mount(): void
    {
        $this->view = in_array((string) request()->route('scorecardView'), ['published', 'review', 'working', 'history'], true) ? (string) request()->route('scorecardView') : 'published';
    }

    public function boot(ScorecardService $scorecardService): void
    {
        $this->scorecardService = $scorecardService;
    }

    public function export()
    {
        return $this->scorecardService->export(auth()->user());
    }

    public function render(): View
    {
        $package = $this->view === 'history' ? null : $this->scorecardService->packageFor(auth()->user(), $this->view);

        return view('livewire.scorecard-workspace', ['package' => $package, 'history' => $this->view === 'history' ? $this->scorecardService->history(auth()->user()) : []]);
    }
}
