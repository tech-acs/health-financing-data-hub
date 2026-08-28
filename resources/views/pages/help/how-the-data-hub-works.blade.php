@php
    $workflowSections = [
        [
            'id' => 'system-controls',
            'eyebrow' => 'Before data moves',
            'title' => 'System controls establish who and what may enter',
            'description' => 'The application does not treat possession of a file as authority to use or publish it.',
            'stages' => [
                [
                    'number' => '01',
                    'title' => 'Register and authorize sources',
                    'roles' => 'Instance administrator',
                    'input' => 'A provider, source system definition, intended country use, and responsible users.',
                    'action' => 'Register the provider and source, configure an ingestion pipeline where needed, and issue a time- and scope-bound source grant.',
                    'output' => 'An active grant defining allowed concepts, periods, geographies, operations, retention, reuse, and publication terms.',
                    'gate' => 'An inactive, expired, revoked, out-of-scope, or unauthorized grant prevents submission, transformation, and later source selection.',
                ],
            ],
        ],
        [
            'id' => 'data-ingestion',
            'eyebrow' => 'Data Ingestion',
            'title' => 'Preserve source evidence and make selection explicit',
            'description' => 'Intake establishes integrity and provenance. It does not silently classify data or decide which competing value is correct.',
            'stages' => [
                [
                    'number' => '02',
                    'title' => 'Submit the payload and metadata envelope',
                    'roles' => 'Source publisher or permitted submitter',
                    'input' => 'A file, API result, manual fallback, or external download covered by a source grant.',
                    'action' => 'Provide publisher, actor, source, concepts, country, period, geography, format, units, currency basis, vintage, contact, and provenance URI.',
                    'output' => 'A preserved source submission with payload identity and a checksum.',
                    'gate' => 'The submitting user and requested operation must match the exact grant scope.',
                ],
                [
                    'number' => '03',
                    'title' => 'Validate and stage the source',
                    'roles' => 'Intake operator and configured pipeline',
                    'input' => 'The preserved submission, metadata envelope, current grant, and applicable parser or pipeline.',
                    'action' => 'Check readability, schema and format, country and period, units and currency, duplicate identity, authorization, provenance, and basic references. Parse source rows without making SHA judgments.',
                    'output' => 'A lossless immutable <code>STAGED</code> source with authorization snapshot and <code>UNMAPPED</code> rows, or a preserved <code>QUARANTINED</code> submission with findings.',
                    'gate' => 'Quarantined content cannot reach source selection, cross-walking, or canonical facts. A correction is a linked new submission, not an overwrite.',
                ],
                [
                    'number' => '04',
                    'title' => 'Decide the source of record',
                    'roles' => 'Statistical reviewer and independently assigned approver',
                    'input' => 'Candidate staged sources covering the same concept, period, and geography.',
                    'action' => 'Assess authority, authorization, conceptual fit, method, completeness, data type, uncertainty, timeliness, and reproducibility. Record discrepancies, limitations, and dissent.',
                    'output' => 'One selected source, separately labelled corroborating and rejected evidence, or a blocked scope. The decision moves from <code>DRAFT</code> to <code>REVIEW</code> and final approval.',
                    'gate' => 'Values are never silently blended. Approval is blocked if no valid selected candidate exists or its authorization is no longer current.',
                ],
            ],
        ],
        [
            'id' => 'health-accounts-engine',
            'eyebrow' => 'Health Accounts Engine',
            'title' => 'Translate governed evidence into reviewable SHA accounts',
            'description' => 'Mapping, selection, reconciliation, and adjustment remain visible decisions with their own versions and approval lineage.',
            'stages' => [
                [
                    'number' => '05',
                    'title' => 'Govern the ICHA mapping rules',
                    'roles' => 'Data analyst, cross-walk reviewer, and mapping approver',
                    'input' => 'Source-system labels or codes, the applicable SHA 2011 code lists, expenditure type, and any split or apportionment method.',
                    'action' => 'Draft a versioned, source- and time-bound rule connecting source meaning to HC, HP, HF, FS, and current or capital expenditure.',
                    'output' => 'An approved reusable cross-walk rule with reviewer, effective dates, method, and mapping history.',
                    'gate' => 'Draft, retired, out-of-period, or unauthorized rules cannot produce approved canonical facts.',
                ],
                [
                    'number' => '06',
                    'title' => 'Map source rows into canonical SHA facts',
                    'roles' => 'Cross-walk analyst or reviewer',
                    'input' => 'Rows from an immutable staged source, the approved source decision, and applicable approved mapping rules.',
                    'action' => 'Apply mappings and approved splits while retaining the source row, staged source, checksum, mapping rule, source decision, and value type in lineage.',
                    'output' => 'Observed canonical SHA facts. Rows remain explicitly mapped, unmatched for review, or governed exclusions; none disappear silently.',
                    'gate' => 'Missing mappings remain in the mapping workspace. Exclusion requires a reason and does not mutate the preserved source payload.',
                ],
                [
                    'number' => '07',
                    'title' => 'Open an accounting round and select inputs',
                    'roles' => 'Accounting-round manager and analyst',
                    'input' => 'Declared reporting periods, approved canonical facts, and their approved source decisions.',
                    'action' => 'Open a named round, declare its periods, and select the exact fact and source-decision pairs that belong to the account build.',
                    'output' => 'A country-scoped accounting round with a governed input set that can support concurrent or later account versions.',
                    'gate' => 'Only open rounds may accept inputs, and selected facts must match the round country and declared period.',
                ],
                [
                    'number' => '08',
                    'title' => 'Assemble the SHA account',
                    'roles' => 'Health accounts analyst',
                    'input' => 'The round input set for one period, geography, and account version.',
                    'action' => 'Create account rows across HC, HP, HF, FS, expenditure type, reported or estimated value type, and coverage status while preserving source and mapping lineage.',
                    'output' => 'A versioned <code>DRAFT</code> SHA account with immutable references back to its canonical facts and source decisions.',
                    'gate' => 'Every fact must declare current or capital expenditure and the selected scope must contain approved canonical facts.',
                ],
                [
                    'number' => '09',
                    'title' => 'Reconcile, adjust, review, and approve',
                    'roles' => 'Analyst, reviewer, and independently assigned account approver',
                    'input' => 'The draft account, expected totals where available, its rows, and complete lineage.',
                    'action' => 'Run read-only reconciliation and structural checks. If justified, append a documented estimated balancing adjustment with method, assumptions, reliability, and separate approval.',
                    'output' => 'An <code>APPROVED</code> release-ready account, or a <code>REJECTED</code> account retaining findings and decision history.',
                    'gate' => 'Critical lineage or quality findings, failed reconciliation, or pending adjustments block account approval and return the account for resolution.',
                ],
            ],
        ],
        [
            'id' => 'analytics-publication',
            'eyebrow' => 'Analytics & Publication',
            'title' => 'Bind approved results into an immutable publication unit',
            'description' => 'Dashboards consume governed packages rather than raw rows or mutable latest values.',
            'stages' => [
                [
                    'number' => '10',
                    'title' => 'Approve dependencies and derive indicators',
                    'roles' => 'Indicator analyst, reference reviewer, and indicator approver',
                    'input' => 'Approved SHA accounts, approved versioned reference inputs, and an indicator contract defining numerator, denominator, unit, method, period, and quality rules.',
                    'action' => 'Review the reference and contract separately, then calculate the indicator for the declared period and geography.',
                    'output' => 'A derived indicator with a dependency manifest, data type, calculation version, quality context, and inherited lineage.',
                    'gate' => 'Indicators cannot calculate directly from raw or staged facts, draft accounts, unapproved references, or unapproved contracts.',
                ],
                [
                    'number' => '11',
                    'title' => 'Assemble the package and clear restricted outputs',
                    'roles' => 'Release analyst and disclosure reviewer',
                    'input' => 'Approved accounts and indicators, declared periods and audience, methods, adjustments, quality assessment, limitations, and all dependency manifests.',
                    'action' => 'Build the release manifest. For restricted-derived outputs, assess re-identification, small cells, geography, uniqueness, sensitive groups, differencing, package combinations, audience, and source terms.',
                    'output' => 'A <code>DRAFT</code> statistical release package with complete dependencies and audience-specific disclosure decisions.',
                    'gate' => 'Uncleared restricted outputs are excluded or safely generalized. Failed quality, disclosure, authorization, or dependency checks prevent package approval.',
                ],
                [
                    'number' => '12',
                    'title' => 'Approve, publish, supersede, or withdraw',
                    'roles' => 'Release reviewer, independently assigned package approver, and release output users',
                    'input' => 'A complete package under <code>REVIEW</code> whose dependencies have passed their gates.',
                    'action' => 'Approve one immutable package as explicitly current for its country and period. Expose draft, review, published, and historical release outputs according to authorization.',
                    'output' => 'An <code>APPROVED</code> current package, published release outputs, governed exports, and preserved release history.',
                    'gate' => 'Material corrections create a superseding package. Serious governance, authorization, safety, or integrity issues may withdraw a release; neither action erases history.',
                ],
            ],
        ],
        [
            'id' => 'simulator',
            'eyebrow' => 'Simulator',
            'title' => 'Run scenarios without changing observed evidence',
            'description' => 'Simulation is an optional downstream consumer of publication, not another route into official health accounts.',
            'stages' => [
                [
                    'number' => '13',
                    'title' => 'Pin a baseline and run a scenario',
                    'roles' => 'Authorized simulator user and asynchronous runner',
                    'input' => 'One approved current release package, selected package cells, versioned external inputs, scenario parameters, model and calibration versions, horizon, contract, and environment.',
                    'action' => 'Create a reproducible bundle fingerprint and process the run asynchronously through <code>QUEUED</code>, <code>RUNNING</code>, and a terminal state.',
                    'output' => 'Private, run-scoped <code>MODELED / PROJECTED</code> results with pinned baseline and bundle lineage.',
                    'gate' => 'A scenario cannot use mutable latest data or cells outside its baseline. Modeled results never become observed facts, package items, or published release outputs.',
                ],
            ],
        ],
    ];
@endphp

<x-app-layout>
    <x-layout.breadcrumbs :items="[['label' => 'Guidance & Reference'], ['label' => 'How the Data Hub Works']]" />
    <x-layout.page-header eyebrow="Product orientation" title="How the Data Hub Works" description="Follow the artifacts, decisions, and review gates that turn country-owned source evidence into approved health financing outputs." />

    <section class="mt-8 grid gap-6 border-b border-border pb-8 lg:grid-cols-[minmax(0,1.4fr)_minmax(18rem,0.6fr)] lg:items-start" aria-labelledby="workflow-introduction">
        <div>
            <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">One governed chain</p>
            <h2 id="workflow-introduction" class="mt-2 text-2xl font-semibold tracking-tight text-foreground">The data changes form, but it never loses its history</h2>
            <p class="mt-3 max-w-3xl text-sm leading-7 text-muted">The Data Hub preserves the submitted evidence, records every interpretation and approval, and publishes only from an immutable release package. Different roles perform different steps; no user is expected to carry the entire chain alone.</p>
        </div>
        <dl class="grid grid-cols-2 gap-x-5 gap-y-4 border-l border-border pl-5 text-sm">
            <div><dt class="text-xs font-bold uppercase tracking-wider text-muted">Primary path</dt><dd class="mt-1 font-semibold text-foreground">Evidence to publication</dd></div>
            <div><dt class="text-xs font-bold uppercase tracking-wider text-muted">Optional branch</dt><dd class="mt-1 font-semibold text-foreground">Approved baseline to scenario</dd></div>
            <div><dt class="text-xs font-bold uppercase tracking-wider text-muted">Solid arrows</dt><dd class="mt-1 font-semibold text-foreground">Artifact advances</dd></div>
            <div><dt class="text-xs font-bold uppercase tracking-wider text-muted">Dashed arrows</dt><dd class="mt-1 font-semibold text-foreground">Review or correction</dd></div>
        </dl>
    </section>

    <x-help.data-hub-flow-diagram class="mt-8" />

    <section class="mt-10" aria-labelledby="stage-guide-title">
        <div class="max-w-3xl">
            <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">Operational guide</p>
            <h2 id="stage-guide-title" class="mt-2 text-2xl font-semibold tracking-tight text-foreground">What happens at each stage</h2>
            <p class="mt-3 text-sm leading-7 text-muted">Each stage names the artifact entering the step, the work performed, the artifact produced, and the condition that can stop or return the work.</p>
        </div>

        <div class="mt-8 space-y-10">
            @foreach ($workflowSections as $section)
                <section aria-labelledby="{{ $section['id'] }}-title">
                    <header class="border-b-2 border-primary pb-4">
                        <p class="text-xs font-bold uppercase tracking-[0.14em] text-primary">{{ $section['eyebrow'] }}</p>
                        <div class="mt-2 grid gap-2 lg:grid-cols-[minmax(16rem,0.8fr)_minmax(0,1.2fr)] lg:items-end">
                            <h3 id="{{ $section['id'] }}-title" class="text-xl font-semibold text-foreground">{{ $section['title'] }}</h3>
                            <p class="text-sm leading-6 text-muted lg:text-right">{{ $section['description'] }}</p>
                        </div>
                    </header>

                    <div class="divide-y divide-border">
                        @foreach ($section['stages'] as $stage)
                            <article class="grid gap-5 py-6 lg:grid-cols-[3.5rem_minmax(13rem,0.55fr)_minmax(0,1.45fr)]">
                                <div class="flex size-10 items-center justify-center rounded-full border border-primary bg-primary-soft font-mono text-sm font-bold text-primary-strong">{{ $stage['number'] }}</div>
                                <div>
                                    <h4 class="font-semibold leading-6 text-foreground">{{ $stage['title'] }}</h4>
                                    <p class="mt-2 text-xs font-semibold uppercase tracking-wider text-muted">Responsible roles</p>
                                    <p class="mt-1 text-sm leading-6 text-muted">{{ $stage['roles'] }}</p>
                                </div>
                                <dl class="grid gap-x-6 gap-y-5 sm:grid-cols-2">
                                    <div>
                                        <dt class="text-xs font-bold uppercase tracking-wider text-primary">What enters</dt>
                                        <dd class="mt-2 text-sm leading-6 text-muted">{!! $stage['input'] !!}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-bold uppercase tracking-wider text-primary">What happens</dt>
                                        <dd class="mt-2 text-sm leading-6 text-muted">{!! $stage['action'] !!}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-bold uppercase tracking-wider text-success">What comes out</dt>
                                        <dd class="mt-2 text-sm leading-6 text-muted">{!! $stage['output'] !!}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs font-bold uppercase tracking-wider text-muted">What can block progress</dt>
                                        <dd class="mt-2 text-sm leading-6 text-muted">{!! $stage['gate'] !!}</dd>
                                    </div>
                                </dl>
                            </article>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
    </section>

    <section class="mt-10 flex flex-col justify-between gap-5 border-t border-border pt-6 sm:flex-row sm:items-center" aria-label="Related help">
        <div>
            <h2 class="font-semibold text-foreground">Explore the framework behind the pipeline</h2>
            <p class="mt-1 text-sm text-muted">Review the SHA 2011 accounting model or browse the verified ICHA vocabulary used by mapping rules.</p>
        </div>
        <div class="flex flex-wrap gap-3">
            <x-ui.button :href="route('help.sha-2011-primer')" variant="secondary">Read the SHA 2011 Primer</x-ui.button>
            <x-ui.button :href="route('help.icha-codes')" variant="secondary">Browse ICHA codes</x-ui.button>
        </div>
    </section>
</x-app-layout>
