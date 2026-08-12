<?php

namespace App\Livewire;

use App\Services\ApprovalService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Component;

class ApprovalGate extends Component
{
    public ?string $decision = null;

    public ?int $workId = null;

    public string $action = 'approve:package';

    public function boot(ApprovalService $approvalService): void
    {
        $this->approvalService = $approvalService;
    }

    public function check(int $workId, string $action): void
    {
        $validated = Validator::make([
            'workId' => $workId,
            'action' => $action,
        ], [
            'workId' => ['required', 'integer', Rule::exists('approval_works', 'id')->where('country_code', config('health_financing.instance.country_code'))],
            'action' => ['required', 'string', Rule::in(config('health_financing.roles.approver.actions'))],
        ])->validate();

        $this->decision = $this->approvalService->check(auth()->user(), [
            'work_id' => $validated['workId'],
            'action' => $validated['action'],
        ])['decision'];
    }

    public function render(): View
    {
        return view('livewire.approval-gate');
    }

    private ApprovalService $approvalService;
}
