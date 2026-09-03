<?php

use App\Models\NationalReportTemplate;
use App\Models\User;
use App\Services\NationalReportTemplateService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use JsonException;

new class extends Component
{
    public string $name = 'National report';
    public string $version = '';
    public string $order = 'executive-summary,methodology,policy-analysis,approved-data';
    public string $executiveSummary = '';
    public string $methodology = '';
    public string $policyAnalysis = '';
    public string $approvedData = '';
    public string $annexConfiguration = '[{"matrix":"hc_hp","order":1,"hierarchy_depth":99,"valuation":"local","notes":"Core matrix."}]';

    public function mount(): void
    {
        $this->authorize('manage national report templates');
    }

    public function save(): void
    {
        $this->validate(['name' => ['required', 'string', 'max:255'], 'version' => ['required', 'string', 'max:50'], 'order' => ['required', 'string'], 'executiveSummary' => ['nullable', 'string', 'max:10000'], 'methodology' => ['nullable', 'string', 'max:10000'], 'policyAnalysis' => ['nullable', 'string', 'max:10000'], 'approvedData' => ['nullable', 'string', 'max:10000']]);
        $chaptersByType = [
            'executive-summary' => ['title' => 'Executive summary', 'content' => $this->executiveSummary, 'blocks' => [['type' => 'narrative', 'content' => $this->executiveSummary], ['type' => 'data', 'query' => 'dashboard.kpi']]],
            'methodology' => ['title' => 'Methodology', 'content' => $this->methodology, 'blocks' => [['type' => 'narrative', 'content' => $this->methodology]]],
            'policy-analysis' => ['title' => 'Policy analysis', 'content' => $this->policyAnalysis, 'blocks' => [['type' => 'narrative', 'content' => $this->policyAnalysis]]],
            'approved-data' => ['title' => 'Approved data', 'content' => $this->approvedData, 'blocks' => [['type' => 'narrative', 'content' => $this->approvedData], ['type' => 'data', 'query' => 'matrix.hc_hp']]],
        ];
        $order = array_map('trim', explode(',', $this->order));
        if (array_diff(array_keys($chaptersByType), $order) !== [] || count($order) !== count(array_unique($order))) {
            $this->addError('order', 'Order must contain each approved chapter exactly once.');

            return;
        }
        $chapters = array_map(fn (string $type): array => ['type' => $type, ...$chaptersByType[$type]], $order);
        $administrator = User::query()->findOrFail((int) Auth::id());
        $service = app(NationalReportTemplateService::class);
        try {
            $annexConfiguration = json_decode($this->annexConfiguration, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->addError('annexConfiguration', 'Annex configuration must be valid JSON.');

            return;
        }
        $active = NationalReportTemplate::query()->where('name', $this->name)->where('status', 'ACTIVE')->latest('activated_at')->first();
        $template = $active === null ? $service->create($administrator, ['name' => $this->name, 'version' => $this->version, 'chapters' => $chapters, 'annex_configuration' => $annexConfiguration]) : $service->createVersion($administrator, $active, $this->version, $chapters, $annexConfiguration);
        $this->reset(['version', 'executiveSummary', 'methodology', 'policyAnalysis', 'approvedData']);
    }

    public function activate(int $templateId): void
    {
        $administrator = User::query()->findOrFail((int) Auth::id());
        $template = NationalReportTemplate::query()->findOrFail($templateId);
        app(NationalReportTemplateService::class)->activate($administrator, $template);
    }
};
?>

<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-foreground">Report Templates</h2></x-slot>
    <div class="py-8"><div class="max-w-7xl mx-auto px-6 space-y-6">
        <x-layout.breadcrumbs :items="[['label' => 'Administration'], ['label' => 'Report templates']]" />
        <x-layout.page-header eyebrow="Analytics & Publication" title="Versioned report templates" description="Create immutable chapter versions from approved publication queries." />
        <x-ui.panel title="Create template version" description="Narrative is plain text. Data blocks remain governed query references.">
            <form wire:submit="save" class="grid gap-4 md:grid-cols-2">
                <x-ui.input wire:model="name" label="Template name" />
                <x-ui.input wire:model="version" label="Version" placeholder="v2" />
                <x-ui.input wire:model="order" label="Chapter order" />
                <x-ui.textarea wire:model="executiveSummary" label="Executive summary" />
                <x-ui.textarea wire:model="methodology" label="Methodology" />
                <x-ui.textarea wire:model="policyAnalysis" label="Policy analysis" />
                <x-ui.textarea wire:model="approvedData" label="Approved data notes" />
                <x-ui.textarea wire:model="annexConfiguration" label="Matrix annexes JSON" hint="Use matrix hc_hp, hp_hf, hc_hf, or fs_hf with order, hierarchy_depth, valuation, and notes." />
                <div><x-ui.button type="submit">Publish version</x-ui.button></div>
            </form>
        </x-ui.panel>
        <x-ui.panel title="Template history" description="Activated versions are retained for artifact reproducibility.">
            <div class="divide-y divide-border">@forelse (NationalReportTemplate::query()->latest()->get() as $template)<div class="flex flex-wrap items-center justify-between gap-4 py-4"><div><p class="font-medium text-foreground">{{ $template->name }} {{ $template->version }}</p><p class="text-sm text-muted">{{ $template->status }} · {{ $template->activated_at?->toDateTimeString() }}</p></div><div class="flex gap-4">@if ($template->status === 'DRAFT')<x-ui.button wire:click="activate({{ $template->id }})" variant="secondary">Activate</x-ui.button>@endif<a class="text-sm font-semibold text-primary" href="{{ route('administration.report-templates.preview', $template) }}">Preview</a></div></div>@empty<x-ui.empty-state title="No template versions" description="Create the first report template version." icon="file" />@endforelse</div>
        </x-ui.panel>
    </div></div>
</x-app-layout>
