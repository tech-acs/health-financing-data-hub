# Consumer Analytics and Publication Plan

This plan covers the four consumer products that turn approved health accounts into policy, audit, analysis, and reporting outputs. Refine each phase before implementation, but preserve the settled architectural constraints below.

## Settled Decisions

- Build four distinct consumer products:
  1. Health Financing Policy Scorecard
  2. Interactive Matrix Tables
  3. Indicator Data Explorer
  4. Automated National Report Engine
- Use the Policy Scorecard rather than a general executive dashboard because the OKF explicitly identifies a Health Financing Scorecard and a Domestic Resource Mobilization Scorecard as accountability outputs.
- Provide corresponding private workspace and public product pages.
- Build Matrix Tables first as the tracer bullet.
- Keep the products in the existing Laravel modular monolith under **Analytics & Publication**.
- Add a shared **Publication Studio** for presentation authoring and governance.
- Keep statistical production, presentation authoring, and published delivery as separate concerns.
- Consume pinned approved statistical release packages. Consumer products must not query raw submissions, mutable latest data, or canonical production tables directly.
- Treat missing data as unavailable, never as zero. Preserve data type, partial scope, adjustments, limitations, provenance, and release identity.
- Use structured, form-based authoring. Do not build a general-purpose drag-and-drop page builder in the initial implementation.

## Product Structure

### Public Website

Provisional information architecture:

- `/` - Home and introduction to the four products
- `/data/scorecard` - Health Financing Policy Scorecard
- `/data/matrix-tables` - Interactive Matrix Tables
- `/data/indicators` - Indicator Data Explorer
- `/data/reports` - National Report library
- `/data/reports/{report}` - Published report detail or download
- Public methodology and "How the Data Hub Works" content

The landing page should introduce and link to the four products. Each product remains a dedicated page rather than being embedded in full on the landing page.

### Private Workspace

Provisional authenticated destinations under **Analytics & Publication**:

- Health Financing Policy Scorecard
- Matrix Tables
- Indicator Explorer
- National Reports
- Publication Studio

Private products may expose deeper approved data and lineage than public products. Draft and review statistical workflows remain in their existing production interfaces rather than leaking into the published consumer products.

### Release Output Naming

Keep release inspection distinct from policy assessment:

- **Release Outputs** - the existing backoffice production and governance view, renamed and moved to `/workspace/release-outputs`, for draft, review, published, and historical statistical release packages.
- **Health Financing Policy Scorecard** - the new `/workspace/policy-scorecard` and `/data/scorecard` consumer product for assessing approved indicators against governed targets and thresholds.

Release Outputs answers whether evidence is approved and traceable. The Health Financing Policy Scorecard answers whether financing performance is on track. They may share the published-release reader, but they have different users, definitions, workflows, and permissions.

### Publication Studio

The studio manages presentation definitions, not statistical values:

- Publication editions
- Scorecard definitions and assessment rules
- Standard matrix-table definitions
- Curated indicator collections
- Report templates
- Presentation preview, review, publication, supersession, and retirement
- Report generation jobs and generated-artifact history

## Architecture

```text
Approved SHA accounts and indicators
                |
     Statistical release package
                |
       Publication edition
       /                 \
Private edition       Public edition
       \                 /
        Published-release reader
       /       |        |       \
 Matrix   Indicators  Scorecard  Reports
```

### Statistical Release Package

The statistical release package remains the governed evidence and value release. It owns country, period, package version, dependencies, quality, methods, adjustments, limitations, provenance, and statistical approval.

### Publication Edition

Add a governed, audience-specific publication artifact that references one approved release package. A publication edition should define:

- Audience: private or public
- Edition identity and version
- Permitted package outputs
- Permitted SHA dimensions and hierarchy levels
- Suppression and generalization rules
- Disclosure-clearance references
- Export and download permissions
- Audience-safe provenance fields
- Limitations and excluded scope
- Publication, supersession, retirement, and withdrawal metadata

Published editions are immutable. Changes create a new version. Package withdrawal must immediately make every related edition unavailable for current consumption.

Use editions instead of duplicating statistical packages for private and public audiences. This preserves the existing current-package semantics while allowing different audience-safe presentations.

### Published-Release Reader

Create one deep read module used by all four products. It should encapsulate:

- Explicit release and edition selection
- Current release selection by period and audience
- Country and audience enforcement
- Matrix projection
- Indicator filtering and series projection
- Release metadata and history
- Disclosure transformations
- Export-ready result sets

Return immutable read objects or typed arrays rather than exposing Eloquent models. Every result should carry package and edition identity, country, period, audience, unit, data type, coverage, partial scope, limitations, adjustment/generalization status, and permitted lineage.

The reader must reject draft, review, rejected, withdrawn, wrong-country, wrong-audience, uncleared, or expired-clearance data before projection.

Start with on-demand queries over immutable released data. Add caching only after measurement, keyed by edition identity, package version, and query fingerprint. Do not add materialized analytics tables preemptively.

### Audience Adapters

Keep public and private entry points separate:

- Private routes authorize the authenticated country-scoped user and select private editions.
- Public routes require no authentication and can select only published public editions.
- Browser input must never be allowed to choose or escalate the audience.
- Public exports must use the same public edition and transformation rules as the rendered page.

## Presentation Definitions

Three artifacts must remain distinct:

1. **Statistical release package** - approved evidence and values.
2. **Presentation definition** - reusable scorecard, table, collection, or report design.
3. **Published product instance** - a versioned definition resolved against a pinned publication edition.

A published product instance must not silently change when either its definition or underlying release changes.

Presentation definitions should use a lifecycle such as:

```text
DRAFT -> REVIEW -> PUBLISHED -> SUPERSEDED or RETIRED
```

Published definitions are immutable. Preview must resolve definitions against an explicit approved release and edition.

## Management Capabilities

### Scorecard Definitions

Editors should manage:

- Scorecard title, description, and policy purpose
- Indicator groups and ordering
- Indicator or matrix bindings
- Baseline and target periods
- Target and benchmark provenance
- Desired direction of change
- Assessment thresholds and status vocabulary
- Explanatory notes and assessment commentary
- Required limitations and provenance display
- Audience
- Preview against an approved release

Scorecard definitions select governed indicators and define reproducible assessment rules. They must not contain arbitrary SQL, PHP, JavaScript, or manually copied statistical values. Missing or partial evidence must produce an explicit `NOT ASSESSED` state rather than a negative performance status.

Defer composite scores, rankings, and weighted indexes until an approved methodology defines weighting, normalization, thresholds, and missing-data treatment. Compact trend charts may support a scorecard row later, but they are not the primary authoring model.

### Standard Matrix Tables

Editors should manage:

- Named table definitions
- Row and column dimensions
- Fixed filters
- Allowed hierarchy depth
- Totals and subtotals
- Labels and explanatory notes
- Default ordering
- Export layout
- Audience availability
- Public suppression and generalization constraints

Private users may construct ad hoc approved-data pivots. Public users may construct only combinations permitted by the public edition.

### Indicator Collections

Reuse existing indicator contracts and derived indicators for statistical definitions and calculations. Add presentation curation for:

- Policy themes and collections
- Display names and descriptions
- Ordering and featured indicators
- Recommended trend or comparison views
- Audience visibility
- Explanatory notes
- Domain-gap and availability messaging

### Report Templates

Editors should manage:

- Versioned templates
- Chapters and section ordering
- Narrative blocks
- Scorecard, metric, chart, matrix, and indicator blocks
- Reusable branding, headers, and footers
- Conditional sections for unavailable data
- Methods, limitations, and provenance appendices
- Preview against an approved release

Generated reports should pin template, definition, publication-edition, package, dependency, and generation-software versions. Store generation status, actor, timestamps, output location, and checksum. Preserve generated reports after supersession while clearly labeling stale or withdrawn evidence.

## Roles and Governance

Refine and implement responsibilities for:

- **Publication editor** - creates presentation definitions and templates.
- **Publication reviewer** - reviews labeling, interpretation, accessibility, and required context.
- **Disclosure reviewer** - approves audience exposure, suppression, and generalization.
- **Statistical approver** - approves the underlying statistical release, not editorial layout.
- **Report generator** - generates reports from published templates and editions.

Instance administration must not imply statistical or publication authority. Preserve separation of duties and immutable decision history.

## Public Disclosure Gap

The current disclosure implementation must be strengthened before any anonymous matrix or export ships:

- Restricted-output checks currently focus on derived indicators.
- SHA accounts and matrix projections need explicit audience-safe disclosure treatment.
- Generalization must transform emitted values rather than merely record a limitation.
- Public matrix rules must constrain dimensions, hierarchy depth, aggregation, differencing, and mosaic risk.
- Expired clearance must make affected output unavailable.

Public routes remain blocked until tests prove that suppressed or generalized source values cannot leak through pages, filters, totals, downloads, or metadata.

## Implementation Phases

### Phase 1: Publication Contract and Safety

- [ ] Refine the publication-edition domain contract and lifecycle.
- [ ] Define permitted-output, dimension, hierarchy, transformation, provenance, and export manifests.
- [ ] Add publication-edition persistence, model, factory, policy, and governance module.
- [ ] Extend disclosure review to account and matrix projections.
- [ ] Apply suppression and generalization before values leave the read module.
- [ ] Implement the shared published-release reader.
- [ ] Add separate private and public audience adapters.
- [ ] Define publication-editor, reviewer, export, and report permissions.
- [ ] Add contract tests for country, audience, release status, withdrawal, clearance expiry, suppression, and generalization.
- [ ] Move the existing Release Outputs published view and export onto the reader without rewriting its draft and review workflows.

Completion criterion: one approved package can produce independently governed private and public read results, and no forbidden value can cross either audience adapter.

### Phase 2: Matrix Tables Tracer Bullet

- [ ] Confirm supported axis and filter combinations across HC, HP, HF, and FS.
- [ ] Implement explicit package, edition, period, geography, expenditure-type, value-type, and coverage selection.
- [ ] Resolve ICHA labels and hierarchy metadata.
- [ ] Implement sparse-cell and unavailable-data semantics without inventing zero values.
- [ ] Mark partial, adjusted, generalized, and suppressed results.
- [ ] Add private lineage drill-down and public-safe provenance.
- [ ] Add release-aware CSV export.
- [ ] Build authenticated and public pages using shared UI components.
- [ ] Use an intentional mobile strategy with horizontal scrolling and persistent row context.
- [ ] Add numerical pivot, filtering, audience, disclosure, export, empty, and responsive-state tests.

Completion criterion: the same matrix definition resolves safely through private and public editions, with correct totals, missing-data behavior, metadata, and exports.

### Phase 3: Indicator Explorer

- [ ] Add filters for period, domain, geography, unit, data type, and quality.
- [ ] Build trends from explicit approved package identities for each period.
- [ ] Keep initial comparisons within one country.
- [ ] Add curated collections, featured indicators, and domain-gap messaging.
- [ ] Add private and public exports through the shared reader.
- [ ] Build authenticated and public pages.
- [ ] Test per-point release identity, missing periods, partial results, clearance, and exports.

Completion criterion: every displayed or exported indicator point identifies its approved release and preserves its evidence limitations.

### Phase 4: Health Financing Policy Scorecard

- [ ] Define the initial mandated indicator set, policy themes, and indicator groups.
- [ ] Define baseline and target periods, desired direction, and target or benchmark provenance.
- [ ] Define the initial status vocabulary, including `ON TRACK`, `NEEDS ATTENTION`, `OFF TRACK`, and `NOT ASSESSED`.
- [ ] Define reproducible assessment thresholds without introducing unsupported composite scores or rankings.
- [ ] Implement versioned scorecard definitions and assessment rules.
- [ ] Implement structured authoring, ordering, preview, review, publication, supersession, and retirement.
- [ ] Resolve every observed value through the published-release reader.
- [ ] Treat missing, partial, suppressed, or otherwise ineligible evidence as not assessed rather than poor performance.
- [ ] Link scorecard indicators to the corresponding Matrix Tables and Indicator Explorer context.
- [ ] Build `/workspace/policy-scorecard` and `/data/scorecard` pages.
- [ ] Test status calculation, target provenance, definition versioning, incompatible bindings, no-data states, audience filtering, and release pinning.

Completion criterion: a published scorecard instance is reproducible from its pinned definition and publication edition, contains no manually entered statistical values, and can explain every assessment status.

### Phase 5: National Report Engine

- [ ] Define the first national report structure and required blocks.
- [ ] Implement versioned report templates and structured authoring.
- [ ] Reuse published scorecard assessments, chart, matrix, and indicator projections.
- [ ] Implement asynchronous report-generation jobs.
- [ ] Persist report runs, manifests, checksums, status, and generated artifacts.
- [ ] Start with print-ready HTML; evaluate PDF dependencies separately before adding one.
- [ ] Build private report management and public report-library pages.
- [ ] Test deterministic regeneration, conditional sections, failed jobs, superseded evidence, withdrawal labels, and public downloads.

Completion criterion: the same pinned report bundle reproduces the same content or reports an explicit incompatibility.

### Phase 6: Performance and External Consumption

- [ ] Measure production-size query and rendering performance.
- [ ] Add package/edition-keyed caching where evidence supports it.
- [ ] Evaluate materialized read models only for measured bottlenecks.
- [ ] Evaluate a versioned open-data interface over the same public reader.
- [ ] Add public download rate limits and operational monitoring where required.

Completion criterion: measured performance targets are met without introducing a second publication path or weakening release governance.

## Cross-Cutting UI Requirements

- Reuse the existing application shell and design-system components.
- Provide a public header and footer without exposing the authenticated workspace sidebar.
- Preserve semantic tokens, typography, tables, filters, badges, and focus behavior.
- Include loading, empty, error, permission, no-cleared-data, superseded, and withdrawn states.
- Make controls keyboard operable and appropriately labeled.
- Provide status text in addition to color.
- Use responsive touch targets and an intentional mobile table strategy.
- Keep release identity, period, publication date, limitations, and provenance visible on public products.

## Contract Tests

- [ ] Only approved pinned releases are consumable.
- [ ] Private and public editions cannot leak into each other.
- [ ] Anonymous users can access only published public editions.
- [ ] Missing or expired clearance removes the affected output.
- [ ] Generalized output never exposes the original value.
- [ ] Suppressed values remain unavailable in pages, totals, metadata, and exports.
- [ ] Missing data never renders or exports as zero.
- [ ] Matrix pivots aggregate correctly across supported SHA dimensions.
- [ ] Every export carries package, edition, period, limitation, and permitted-lineage metadata.
- [ ] Withdrawal immediately blocks current consumption.
- [ ] Superseded releases remain available only through governed history behavior.
- [ ] Published presentation definitions and generated reports are reproducible.
- [ ] Every scorecard assessment identifies its rule, target provenance, observed release value, and resulting status.
- [ ] Missing or partial scorecard evidence produces `NOT ASSESSED`, never zero or an adverse status.
- [ ] Existing Release Outputs draft and review behavior remains intact.

## Refinement Questions

- [ ] Confirm final public and private route names and navigation labels.
- [ ] Define the first public matrix's permitted dimensions and ICHA hierarchy depth.
- [ ] Define whether public editions are published per package, per product, or as one edition shared by all products.
- [ ] Define publication-edition review and supersession authority.
- [ ] Define the initial mandated scorecard indicators and policy groups.
- [ ] Identify the authoritative national commitment, target, and benchmark sources.
- [ ] Confirm scorecard status labels, directionality rules, and thresholds.
- [ ] Decide whether assessment commentary requires separate editorial review.
- [ ] Decide whether compact trend charts are required alongside scorecard rows.
- [ ] Keep composite scores, weights, and rankings deferred unless an approved methodology is supplied.
- [ ] Define the first indicator collections and featured indicators.
- [ ] Define the first national report template, languages, branding, and output formats.
- [ ] Decide whether generated reports require archival storage and retention rules beyond existing release history.
- [ ] Confirm public-shell behavior and whether methodology/help pages move outside authentication.
- [ ] Evaluate charting and PDF libraries before changing dependencies.
- [ ] Define accessibility, localization, SEO, analytics, rate-limit, and download-monitoring requirements for public pages.

## Validation

Run focused tests during each phase, then complete the relevant project checks:

```bash
vendor/bin/pint --dirty --format agent
npm run build
php artisan view:cache
php artisan route:list
php artisan test --compact
git diff --check
```

Report unrelated pre-existing static-analysis failures separately rather than weakening new-code expectations.

## Source Material

Before refinement or implementation, review:

- `/home/nahom/Documents/Health-Financing-Specs/first-release-product-spec.md`
- `/home/nahom/Documents/Health-Financing-Specs/implementation-spec.md`
- `/home/nahom/Documents/Health-Financing-Wiki/system/architecture.md`
- `/home/nahom/Documents/Health-Financing-Wiki/system/analytics-systems.md`
- `/home/nahom/Documents/Health-Financing-Wiki/system/data-architecture.md`
- `/home/nahom/Documents/Health-Financing-Wiki/policy-outputs/index.md`
- `/home/nahom/Documents/Health-Financing-Wiki/governance/transparency-tools.md`

When older wiki architecture language conflicts with the resolved first-release specifications, preserve the approved-package publication seam unless the product contract is explicitly revised.
