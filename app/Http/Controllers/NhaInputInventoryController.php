<?php

namespace App\Http\Controllers;

use App\Services\NhaInputInventoryService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class NhaInputInventoryController extends Controller
{
    public function __construct(private readonly NhaInputInventoryService $inventory) {}

    public function __invoke(Request $request): View
    {
        $validated = $request->validate(['year' => ['required', 'date_format:Y']]);
        $year = $validated['year'];
        $assessment = $this->inventory->assess($request->user(), $year);
        $reportingYears = $this->inventory->reportingYears();

        return view('pages.health-accounts.input-inventory', compact('assessment', 'year', 'reportingYears'));
    }
}
