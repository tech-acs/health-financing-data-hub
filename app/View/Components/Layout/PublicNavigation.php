<?php

namespace App\View\Components\Layout;

use App\Services\PresentationModuleService;
use Illuminate\Http\Request;
use Illuminate\View\Component;
use Illuminate\View\View;

class PublicNavigation extends Component
{
    public function __construct(PresentationModuleService $service, Request $request)
    {
        $this->modules = $service->navigation($request->user());
    }

    /** @var array<int, array<string, mixed>> */
    public readonly array $modules;

    public function render(): View
    {
        return view('components.layout.public-navigation');
    }
}
