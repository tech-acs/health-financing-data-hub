# Deferred Implementation Phases

Status: deferred after completion of Phase 2 on 2026-08-17.

This roadmap continues the application implementation review against:

- `/home/nahom/Documents/Health-Financing-Wiki`
- `/home/nahom/Documents/Health-Financing-Specs/first-release-product-spec.md`
- `/home/nahom/Documents/Health-Financing-Specs/implementation-spec.md`

## Completed Boundary

Phase 1 established the country-scoped correctness and governance foundation. Phase 2 completed the governed source-intake tracer bullet from authorized submission through immutable staging, reviewed mapping, and traceable canonical facts.

At the Phase 2 boundary:

- Payloads are preserved for API, file, manual, and external-reference submissions.
- Staging uses pinned parser behavior and immutable payload identity.
- Cross-walking revalidates current grant scope and approved source decisions.
- Grant and mapping approval require active action-scoped authority and prevent self-approval.
- Canonical allocations prevent duplicate rule application and lock split-ratio checks.
- The full suite passed with 179 tests, 175 passing, 4 skipped, and 685 assertions.
- PHPStan, Pint, Vite, Blade compilation, route listing, `git diff --check`, and focused PostgreSQL 18 tests and rollback passed.

The working tree also contains a broad pre-existing Livewire-to-single-file-page rewrite. No commit was created at this boundary. Preserve unrelated work and inspect `git status` before resuming.

## Phase 3: SHA Accounts And Quality Gates

Build the governed statistical-account boundary on canonical facts.

- Assemble immutable, versioned Ethiopia SHA 2011 accounts from approved canonical facts through a pinned dataset boundary.
- Support the admitted HC, HP, HF, and FS dimensions; distinguish current and capital expenditure.
- Preserve partial cross-tabs and unknown values without treating missing values as zero.
- Run reconciliation as read-only checks with quantified gaps and scoped findings.
- Append balancing adjustments without mutating source or mapped facts; require method, assumptions, reliability, type, reviewer, and provenance.
- Enforce `DRAFT -> REVIEW -> APPROVED` or `REJECTED`, separation of duties, and exact action/time-scoped approval authority.
- Block approval for unresolved authorization, provenance, structure, mapping, reconciliation, material-gap, or adjustment findings.
- Record contextual materiality, limitations, excluded scope, source lineage, mapping lineage, and quality decisions.

Completion criteria:

- A representative mapped Ethiopia dataset produces a versioned SHA account with complete lineage.
- Reconciliation cannot mutate original or mapped facts.
- An incomplete split allocation, unknown critical value, unresolved material gap, or unreviewed adjustment blocks account approval.
- A valid partial account explicitly identifies its included and excluded scope.

## Phase 4: Indicators And Disclosure Eligibility

Produce governed analytical outputs from approved accounts and approved references only.

- Complete versioned indicator contracts for numerator, denominator, unit, period, source path, calculation, quality rules, limitations, reviewer, and dependencies.
- Require pinned, approved SHA account and reference-input versions; reject mutable-latest or raw-fact calculation paths.
- Preserve exact calculation inputs, unrounded values, display precision, data type, limitations, and dependency lineage.
- Represent unsupported domains as explicit domain gaps rather than zero or an unexplained proxy.
- Apply restricted-output disclosure review for source terms, audience, small cells, geography, uniqueness, sensitive groups, differencing, and mosaic risk.
- Support suppression or safe generalization while preserving the original governed artifact and review history.
- Require audience-specific re-review for broader or public sharing.

Completion criteria:

- Every derived indicator resolves exclusively through approved, version-pinned dependencies.
- Missing or weak evidence produces an unavailable/domain-gap result rather than a fabricated value.
- Restricted-derived outputs cannot become release-eligible without current, audience-specific clearance.

## Phase 5: Statistical Release And Private Release Outputs

Make the statistical release package the immutable publication unit.

- Bind country, declared periods, release version, scope, dependency manifest, SHA accounts, indicators, quality, limitations, methods, adjustments, disclosure decisions, provenance, and approval.
- Block package approval until every included dependency passes its account, indicator, quality, authorization, and disclosure gates.
- Support scoped partial packages with explicit included and excluded outputs.
- Enforce exactly one explicitly current approved package per Ethiopia country-period without resolving a mutable latest package dynamically.
- Implement immutable supersession and withdrawal with reason, scope, impact, dependency propagation, and preserved history.
- Back release output `WORKING`, `REVIEW`, and `PUBLISHED` views with the appropriate governed states.
- Ensure published values expose period, source, data type, adjustments, limitations, partial scope, domain gaps, and lineage.
- Restrict exports to approved package content and carry the package manifest and limitations with the export.

Completion criteria:

- A package cannot outrun any dependency gate or be self-approved by its preparer.
- Published release output values come only from the explicit current approved package.
- Draft, rejected, raw, superseded-as-current, and uncleared restricted outputs cannot appear in published views or exports.
- Supersession and withdrawal preserve prior package identity and full dependency traceability.

## Phase 6: Simulator Seam And Acceptance Hardening

Finish the first-release contract seam without implementing simulator science.

- Pin an approved baseline package, selected SHA cells, external input versions, parameters and units, model and calibration versions, horizon, contract/schema version, country, and environment.
- Enforce asynchronous `QUEUED`, `RUNNING`, `SUCCEEDED`, `FAILED`, and `CANCELLED` transitions.
- Keep `MODELED/PROJECTED` results private, run-scoped, and physically and semantically separate from observed facts and statistical releases.
- Preserve reproducibility through bundle fingerprints and report explicit incompatibility when a pinned simulator baseline is unavailable.
- Disclose superseded or withdrawn baselines on existing runs without mutating their pinned history.
- Complete the externally observable Ethiopia acceptance flow: authorized submission -> staged source -> reviewed mapping -> SHA account -> indicator -> disclosure and quality gates -> approved package -> published private release outputs.
- Exercise PostgreSQL constraints, country scope, authorization expiry/revocation, self-approval prevention, immutable history, dependency propagation, and failure paths across the complete flow.

Completion criteria:

- A simulator run cannot consume mutable-latest data or write modeled output into observed facts or approved releases.
- The end-to-end acceptance suite proves every approved value is traceable through its package manifest to source, method, review, and approval context.
- The first-release acceptance conditions in the product specification pass on PostgreSQL.

## Restart Order

1. Re-read the two specifications and repository rules; treat them as authoritative over this summary.
2. Inspect the current worktree and preserve unrelated or concurrent changes.
3. Re-run the Phase 2 focused tests, full suite, PHPStan, and PostgreSQL migration checks to establish a green baseline.
4. Start Phase 3 with a contract-level failing test for account eligibility and immutable lineage.
5. Complete and verify one phase before beginning the next; retain PostgreSQL as the authoritative database lane and SQLite as the fast test lane.

## Explicitly Deferred Beyond First Release

- Simulator equations, calibration science, uncertainty methods, and full simulator user experience.
- Shared multi-country tenancy, regional comparison, ranking, or aggregation.
- Togo, Sierra Leone, Botswana, or other country deployments.
- Claims and eLMIS as normative source families unless separately admitted.
- Production-side satellite-account extensions beyond SHA 2011 health-expenditure accounts.
