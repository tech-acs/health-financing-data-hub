# Restructuring Implementation Backlog

Status: Proposed local backlog for review; no GitHub issues have been created.

Terminology update: in this historical backlog, “Warehouse” refers to the **data lake** and “Exchange” refers to the **data warehouse**. See `CONTEXT.md` for the canonical terminology.

The [restructuring specification](restructuring-specification.md) is the scope and acceptance reference. Work begins after approval. Phases express dependencies, not duration estimates.

## Phase 1 — Establish boundaries and prove the external handoff

### 1. Define module interfaces and ownership
- Inventory existing services, models, routes and workflows against the agreed boundaries.
- Specify module-owned writes and cross-module operations within the Laravel application.
- Identify shared infrastructure and remove assumptions that reusable data requires NHA context.
- Acceptance: every affected capability has an owner and explicit cross-module dependencies; architecture checks can enforce the intended seams.

### 2. Verify the HAPT interchange contract
- Confirm the target HAPT version, supported templates, country-specific classifications and available outputs.
- Obtain representative permitted input/output examples and perform a narrow manual handoff.
- Record which steps are operator-mediated and what provenance can be recovered.
- Acceptance: demonstrated export/process/import path with documented field mappings and limits. Unsupported automation remains outside scope.
- Dependency: access to the target tool and representative artifacts; track as a feasibility gate, not an assumed capability.

## Phase 2 — Warehouse lifecycle and collection separation

### 3. Implement dataset series, editions, versions and metadata
- Preserve original readable source data with explicit coverage and immutable version identity.
- Keep the existing source-assigned collection configuration experience.
- Acceptance: monthly editions coexist; correcting one edition creates a new version without mutating prior evidence.

### 4. Separate acquisition/parsing from semantic processing
- Retain acquisition connectors and parsing capabilities.
- Move aggregation and other semantic operations to Data Processing.
- Expose structural previews and actionable failures for messy or incompatible inputs.
- Acceptance: collection alone neither aggregates source evidence nor starts a processing workflow.

## Phase 3 — User-triggered Data Processing

### 5. Implement configurable workflows and versioned runs
- Managers configure named inputs, defaults, mappings, steps and selected outputs.
- Users explicitly initiate workflows over pinned Warehouse and/or Exchange versions.
- Preserve configuration, parameters, available processor versions and validation findings.
- Acceptance: multi-input processing is traceable; changing a configuration does not change the explanation of an earlier run; new inputs do not auto-run workflows.

### 6. Separate reusable transformations from accounting decisions
- Remove accounting-round prerequisites from general-purpose processing.
- Keep accounting-specific source selection, allocation and balancing owned by Health Accounts.
- Support independent processing of the same input evidence for different uses.
- Acceptance: a budget dataset can be prepared without ICHA mappings or an accounting round; repeated processing runs do not share accidental source-row mapping state.

## Phase 4 — Data Exchange

### 7. Implement schema-flexible admission and storage
- Support dataset-specific contracts and a shared metadata envelope without universal data columns.
- Implement explicit optional relationships between dataset versions and fields.
- Keep intermediate processing results outside the Exchange.
- Acceptance: two substantially different dataset structures are admitted independently; invalid outputs remain actionable within their runs.

### 8. Implement discovery and controlled consumption
- Provide permission-aware catalogue, previews and exports.
- Keep admission separate from public publication and application compatibility.
- Acceptance: an authorized non-NHA analyst uses Exchange data without creating an accounting round; unauthorized access is denied across UI and exports.

### 9. Implement dependency impact and authorization propagation
- Flag results with updated input versions and keep reruns explicit.
- Block incompatible processing and disallowed uses following scoped withdrawals.
- Preserve permitted audit history and notify affected application workflows.
- Acceptance: meaningful correction, schema-drift and withdrawal scenarios are covered end to end.

## Phase 5 — Applications and external tools

### 10. Adapt Health Accounts to consume Exchange datasets
- Define application input requirements and bindings.
- Keep NHA methods, output approval and publication within the application.
- Acceptance: compatible Exchange inputs produce accounts with pinned lineage; accounts are not written back into the Exchange.

### 11. Implement the verified HAPT handoff
- Build adapters only for the formats validated in item 2.
- Support explicit export and return steps, preserving artifacts and manual-step provenance.
- Route prepared data through processing admission, and final accounts to Health Accounts.
- Acceptance: a representative handoff completes with correct ownership and traceability; no unsupported API is assumed.

## Phase 6 — Integrated UI and acceptance

### 12. Reorganize navigation and role-oriented workflows
- Introduce Data Warehouse, Data Processing, Data Exchange and Applications navigation, keeping Administration separate.
- Expose manager configuration separately from everyday execution tasks.
- Reuse the design system and application shell; implement responsive, accessible states.
- Acceptance: complete the budget-steward and non-NHA analyst walkthroughs without unnecessary accounting steps.

### 13. Validate the consolidated architecture
- Exercise all specification completion criteria, including different schemas, manual run initiation, immutable versions and restricted access.
- Run relevant automated tests, UI build/view/route checks, formatting and configured static analysis as required by repository instructions.
- Identify remaining external-tool limitations explicitly rather than claiming unsupported integrations.
- Acceptance: report evidence against each completion criterion and any blocked HAPT verification.

## Deferred scope

- Separate deployments and standalone product packaging.
- Multi-country tenancy or federation.
- A universal health-financing data schema.
- PDF/document extraction.
- Automatic processing triggers.
- Returning application outputs to the Exchange.
- OneHealth implementation, another complete analytical engine, or replacement of HAPT before equivalence is established.

## Decisions to finalize during implementation design

Concrete persistence formats, module namespace layout, operation signatures, queue execution strategy and UI layouts remain engineering choices. Resolve them against the approved boundaries and representative datasets; escalate any choice that changes the agreed product behavior.
