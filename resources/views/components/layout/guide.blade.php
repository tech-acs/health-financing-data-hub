@php
    $sourceSubmission = \App\Models\SourceSubmission::class;
    $sourceDecision = \App\Models\SourceDecision::class;
    $sourceMappingRule = \App\Models\SourceMappingRule::class;
    $shaAccount = \App\Models\ShaAccount::class;
    $indicatorContract = \App\Models\IndicatorContract::class;
    $disclosureClearance = \App\Models\DisclosureClearance::class;
    $releasePackage = \App\Models\StatisticalReleasePackage::class;

    $guideSteps = [
        [
            'number' => '01',
            'area' => 'System controls',
            'title' => 'Register and authorize sources',
            'roles' => 'Instance administrator',
            'summary' => 'Establish who may provide source evidence and exactly how it may be used.',
            'tasks' => ['Register the provider and source.', 'Configure an ingestion pipeline where needed.', 'Define the grant scope, terms, and effective dates.', 'Submit the grant for review and activate it.'],
            'output' => 'An active grant defining the concepts, periods, geographies, operations, and publication terms that may be used.',
            'gate' => 'An inactive, expired, revoked, out-of-scope, or unauthorized grant stops the workflow.',
            'links' => [['label' => 'Open source authorization', 'url' => route('administration.authorization-grants'), 'allowed' => Gate::allows('viewAny', \App\Models\SourceAuthorizationGrant::class)]],
        ],
        [
            'number' => '02',
            'area' => 'Data Ingestion',
            'title' => 'Submit the payload and metadata',
            'roles' => 'Source publisher or permitted submitter',
            'summary' => 'Send source evidence with enough metadata to identify and interpret it safely.',
            'tasks' => ['Select an active authorization grant.', 'Complete the publisher, period, geography, units, and currency fields.', 'Attach the file or provide the permitted payload.', 'Submit the source evidence.'],
            'output' => 'A preserved source submission with payload identity and a checksum.',
            'gate' => 'The submitting user and requested operation must match the exact grant scope.',
            'links' => [['label' => 'Submit source evidence', 'url' => route('workspace.sources.create'), 'allowed' => Gate::allows('create', $sourceSubmission)]],
        ],
        [
            'number' => '03',
            'area' => 'Data Ingestion',
            'title' => 'Validate and stage the source',
            'roles' => 'Intake operator and configured pipeline',
            'summary' => 'Check the incoming evidence and preserve it as staged data or quarantine it with findings.',
            'tasks' => ['Review the submission status and validation findings.', 'Confirm the payload, metadata, authorization, and provenance.', 'Correct quarantined submissions instead of editing preserved evidence.', 'Verify the staged source and its immutable identity.'],
            'output' => 'A lossless immutable STAGED source with an authorization snapshot, or a preserved QUARANTINED submission with findings.',
            'gate' => 'Quarantined content cannot reach source selection, cross-walking, or canonical facts.',
            'links' => [['label' => 'Review source datasets', 'url' => route('workspace.sources.index'), 'allowed' => Gate::allows('viewAny', $sourceSubmission)]],
        ],
        [
            'number' => '04',
            'area' => 'Data Ingestion',
            'title' => 'Decide the source of record',
            'roles' => 'Statistical reviewer and independently assigned approver',
            'summary' => 'Choose which eligible candidate represents the source of record for a defined scope.',
            'tasks' => ['Create a source decision for the relevant scope.', 'Assess authority, fit, completeness, uncertainty, and reproducibility.', 'Select one source and classify corroborating or rejected evidence.', 'Submit the decision for independent approval.'],
            'output' => 'One selected source, separately labelled corroborating and rejected evidence, or a blocked scope.',
            'gate' => 'Approval is blocked if no valid selected candidate exists or its authorization is no longer current.',
            'links' => [['label' => 'Review source decisions', 'url' => route('workspace.sources.decisions'), 'allowed' => Gate::allows('viewAny', $sourceDecision)]],
        ],
        [
            'number' => '05',
            'area' => 'Health Accounts Engine',
            'title' => 'Govern the ICHA mapping rules',
            'roles' => 'Data analyst, cross-walk reviewer, and mapping approver',
            'summary' => 'Translate source-system meaning into versioned SHA 2011 classification rules.',
            'tasks' => ['Find the source label or code to map.', 'Set the HC, HP, HF, and FS dimensions.', 'Declare current or capital expenditure and any split method.', 'Submit the versioned rule for approval.'],
            'output' => 'An approved reusable cross-walk rule with reviewer, effective dates, method, and mapping history.',
            'gate' => 'Draft, retired, out-of-period, or unauthorized rules cannot produce approved canonical facts.',
            'links' => [['label' => 'Review cross-walk rules', 'url' => route('workspace.sources.crosswalks.view', ['crosswalkView' => 'rules']), 'allowed' => Gate::allows('viewAny', $sourceMappingRule)]],
        ],
        [
            'number' => '06',
            'area' => 'Health Accounts Engine',
            'title' => 'Map rows into canonical SHA facts',
            'roles' => 'Cross-walk analyst or reviewer',
            'summary' => 'Apply approved mapping rules without losing the source row or its lineage.',
            'tasks' => ['Open the mapping workspace and select an unmapped row.', 'Choose an approved mapping rule.', 'Preview the transformation and split, if applicable.', 'Apply the mapping or record a reasoned exclusion.'],
            'output' => 'Observed canonical SHA facts, plus explicitly unmapped rows or governed exclusions where applicable.',
            'gate' => 'Missing mappings remain in the mapping workspace. Exclusion requires a reason and never mutates the source payload.',
            'links' => [['label' => 'Open mapping workspace', 'url' => route('workspace.sources.crosswalks.view', ['crosswalkView' => 'mapping-workspace']), 'allowed' => Gate::allows('viewAny', $sourceMappingRule)]],
        ],
        [
            'number' => '07',
            'area' => 'Health Accounts Engine',
            'title' => 'Open an accounting round and select inputs',
            'roles' => 'Accounting-round manager and analyst',
            'summary' => 'Define the governed production exercise and the exact approved inputs it will use.',
            'tasks' => ['Create an accounting round with its purpose and scope.', 'Declare the reporting periods and methodology metadata.', 'Select approved canonical facts and source decisions.', 'Keep the round open while inputs are being assembled.'],
            'output' => 'A country-scoped accounting round with a governed input set.',
            'gate' => 'Only open rounds may accept inputs, and selected facts must match the round country and declared period.',
            'links' => [['label' => 'Open accounting rounds', 'url' => route('workspace.sha.rounds'), 'allowed' => Gate::allows('manage accounting rounds')]],
        ],
        [
            'number' => '08',
            'area' => 'Health Accounts Engine',
            'title' => 'Assemble the SHA account',
            'roles' => 'Health accounts analyst',
            'summary' => 'Turn the round input set into a versioned account with explicit dimensions and lineage.',
            'tasks' => ['Select the accounting round and account scope.', 'Assemble rows across the SHA dimensions and expenditure type.', 'Review reported or estimated value type and coverage status.', 'Inspect the generated rows and preserved lineage.'],
            'output' => 'A versioned DRAFT SHA account with immutable references to canonical facts and source decisions.',
            'gate' => 'Every fact must declare current or capital expenditure and the selected scope must contain approved facts.',
            'links' => [['label' => 'Create a SHA account', 'url' => route('workspace.sha.accounts.create'), 'allowed' => Gate::allows('create', $shaAccount)]],
        ],
        [
            'number' => '09',
            'area' => 'Health Accounts Engine',
            'title' => 'Reconcile, adjust, review, and approve',
            'roles' => 'Analyst, reviewer, and independently assigned account approver',
            'summary' => 'Test whether the account is structurally complete, reconciled, and ready for release.',
            'tasks' => ['Run reconciliation and structural checks.', 'Review critical findings and resolve what can be corrected.', 'Add a documented balancing adjustment only when justified.', 'Submit the account for independent review and approval.'],
            'output' => 'An APPROVED release-ready account, or a REJECTED account retaining findings and decision history.',
            'gate' => 'Critical lineage or quality findings, failed reconciliation, or pending adjustments block approval.',
            'links' => [['label' => 'Review reconciliation checks', 'url' => route('workspace.sha.accounts.view', ['shaView' => 'reconciliation-checks']), 'allowed' => Gate::allows('viewAny', $shaAccount)]],
        ],
        [
            'number' => '10',
            'area' => 'Analytics & Publication',
            'title' => 'Approve dependencies and derive indicators',
            'roles' => 'Indicator analyst, reference reviewer, and indicator approver',
            'summary' => 'Calculate indicators only from approved accounts, references, and versioned contracts.',
            'tasks' => ['Review or register the versioned reference input.', 'Review the indicator definition, dependencies, and quality rules.', 'Confirm the period and geography.', 'Calculate and inspect the derived result.'],
            'output' => 'A derived indicator with a dependency manifest, calculation version, quality context, and inherited lineage.',
            'gate' => 'Indicators cannot calculate from raw or staged facts, draft accounts, unapproved references, or unapproved contracts.',
            'links' => [['label' => 'Open indicator workspace', 'url' => route('workspace.analytics.indicators'), 'allowed' => Gate::allows('viewAny', $indicatorContract)]],
        ],
        [
            'number' => '11',
            'area' => 'Analytics & Publication',
            'title' => 'Assemble the package and clear restricted outputs',
            'roles' => 'Release analyst and disclosure reviewer',
            'summary' => 'Collect approved outputs into a release package and resolve disclosure requirements.',
            'tasks' => ['Select approved accounts and derived indicators.', 'Declare the periods, audience, methods, quality, and limitations.', 'Review restricted outputs for disclosure risks.', 'Assemble the package and submit it for review.'],
            'output' => 'A DRAFT statistical release package with complete dependencies and audience-specific disclosure decisions.',
            'gate' => 'Uncleared restricted outputs are excluded or safely generalized. Failed quality, disclosure, authorization, or dependency checks prevent approval.',
            'links' => [
                ['label' => 'Review disclosure clearances', 'url' => route('workspace.governance.disclosure-clearances'), 'allowed' => Gate::allows('viewAny', $disclosureClearance)],
                ['label' => 'Open release packages', 'url' => route('workspace.releases.view', ['releaseView' => 'catalogue']), 'allowed' => Gate::allows('viewAny', $releasePackage)],
            ],
        ],
        [
            'number' => '12',
            'area' => 'Analytics & Publication',
            'title' => 'Approve and publish the release',
            'roles' => 'Release reviewer, package approver, and release output users',
            'summary' => 'Make one complete package current and expose its governed outputs to the appropriate audience.',
            'tasks' => ['Review the package manifest and dependency gates.', 'Approve the package as current for its country and period.', 'Verify the published release outputs.', 'Use supersession or withdrawal for later governed corrections.'],
            'output' => 'An APPROVED current package, published release outputs, governed exports, and preserved release history.',
            'gate' => 'Material corrections create a superseding package. Serious governance or integrity issues may withdraw a release; neither action erases history.',
            'links' => [
                ['label' => 'Review release packages', 'url' => route('workspace.releases.view', ['releaseView' => 'catalogue']), 'allowed' => Gate::allows('viewAny', $releasePackage)],
                ['label' => 'View release outputs', 'url' => route('workspace.release-outputs.view', ['releaseOutputView' => 'published']), 'allowed' => Gate::allows('view release outputs')],
            ],
        ],
    ];
@endphp

<div x-data="guidePanel" x-on:guide-open.window="openGuide()" x-on:keydown.escape.window="closeGuide()" x-cloak>
    <div x-show="open" x-transition.opacity class="fixed inset-0 z-50 bg-foreground/40" aria-hidden="true" @click="closeGuide()"></div>

    <aside x-show="open" x-transition:enter="transition ease-out duration-200" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0" x-transition:leave="transition ease-in duration-150" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full" x-trap.inert.noscroll="open" class="fixed inset-y-0 right-0 z-50 flex w-full max-w-lg flex-col border-l border-border bg-surface shadow-xl" role="dialog" aria-modal="true" aria-labelledby="guide-title">
        <div class="flex items-start justify-between gap-4 border-b border-border px-5 py-4 sm:px-7">
            <div>
                <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">Getting started</p>
                <h2 id="guide-title" x-ref="heading" tabindex="-1" class="mt-1 text-lg font-semibold text-foreground focus-visible:outline-none">Health Financing Data Hub Workflow Guide</h2>
            </div>
            <button type="button" @click="closeGuide()" class="rounded-md p-2 text-muted hover:bg-surface-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" aria-label="Close guide"><x-ui.icon name="close" size="5" /></button>
        </div>

        <div class="flex-1 overflow-y-auto px-5 py-6 sm:px-7">
            <div class="flex items-center justify-between gap-4 text-xs font-semibold text-muted">
                <span x-text="`Step ${step} of ${total}`"></span>
                <button type="button" @click="goTo(1)" class="text-primary hover:text-primary-strong focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">Restart</button>
            </div>
            <div class="mt-3 flex gap-1" role="progressbar" aria-label="Guide progress" aria-valuemin="1" aria-valuemax="12" x-bind:aria-valuenow="step">
                @foreach ($guideSteps as $index => $guideStep)
                    <span class="h-1.5 flex-1 rounded-full" x-bind:class="step >= {{ $index + 1 }} ? 'bg-primary' : 'bg-surface-muted'"></span>
                @endforeach
            </div>

            @foreach ($guideSteps as $index => $guideStep)
                <section x-show="step === {{ $index + 1 }}" class="mt-8 space-y-5" aria-labelledby="guide-step-{{ $index + 1 }}-title">
                    <div class="flex items-center gap-3 text-sm font-semibold text-primary"><span class="font-mono">{{ $guideStep['number'] }}</span><span>{{ $guideStep['area'] }}</span></div>
                    <h3 id="guide-step-{{ $index + 1 }}-title" class="text-2xl font-semibold tracking-tight text-foreground">{{ $guideStep['title'] }}</h3>
                    <p class="text-sm leading-6 text-muted">{{ $guideStep['summary'] }}</p>
                    <div>
                        <p class="text-xs font-bold uppercase tracking-wider text-primary">What to do</p>
                        <ol class="mt-3 list-decimal space-y-2 pl-5 text-sm leading-6 text-muted">
                            @foreach ($guideStep['tasks'] as $task)
                                <li class="pl-1">{{ $task }}</li>
                            @endforeach
                        </ol>
                    </div>
                    <div class="grid gap-5 border-y border-border py-5 sm:grid-cols-2">
                        <div><p class="text-xs font-bold uppercase tracking-wider text-muted">Responsible roles</p><p class="mt-2 text-sm leading-6 text-muted">{{ $guideStep['roles'] }}</p></div>
                        <div><p class="text-xs font-bold uppercase tracking-wider text-success">What comes out</p><p class="mt-2 text-sm leading-6 text-muted">{{ $guideStep['output'] }}</p></div>
                    </div>
                    <div class="rounded-md border border-border bg-surface-muted px-4 py-3"><p class="text-xs font-bold uppercase tracking-wider text-muted">What can block progress</p><p class="mt-1 text-sm leading-6 text-muted">{{ $guideStep['gate'] }}</p></div>
                    @php
                        $primaryLink = collect($guideStep['links'])->first(fn (array $link): bool => $link['allowed']);
                        $hasLinks = $primaryLink !== null;
                    @endphp
                    @if ($hasLinks)
                        <x-ui.button :href="$primaryLink['url']" @click="followStep({{ min($index + 2, 12) }})">{{ $primaryLink['label'] }} <x-ui.icon name="arrow-right" size="4" /></x-ui.button>
                    @else
                        <x-ui.button type="button" disabled variant="secondary">Workspace unavailable <x-ui.icon name="arrow-right" size="4" /></x-ui.button>
                        <p class="text-xs leading-5 text-muted">This workspace requires another authorized role in your workspace.</p>
                    @endif
                </section>
            @endforeach
        </div>

        <div class="flex items-center justify-between gap-3 border-t border-border px-5 py-4 sm:px-7">
            <button type="button" @click="goTo(step - 1)" x-bind:disabled="step === 1" class="inline-flex min-h-10 items-center justify-center rounded-md border border-border bg-surface px-4 py-2 text-sm font-semibold text-foreground transition-colors hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:cursor-not-allowed disabled:opacity-50">Back</button>
            <button type="button" @click="step === total ? finish() : goTo(step + 1)" class="inline-flex min-h-10 items-center justify-center gap-2 rounded-md border border-primary bg-primary px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-primary-strong focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"><span x-text="step === total ? 'Finish' : 'Next'"></span><x-ui.icon name="arrow-right" size="4" x-show="step !== total" /></button>
        </div>
    </aside>
</div>
