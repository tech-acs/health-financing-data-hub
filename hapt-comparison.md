# HAPT Comparison

## Purpose

This report compares the Health Financing Data Hub with the World Health Organization's *Health accounts production tool (HAPT): user guide*.

The comparison is intended to guide product scope. It is not a proposal to reproduce HAPT feature-for-feature. The Data Hub is a governed, country-scoped platform built around source provenance, accounting rounds, review, reproducibility, and publication.

## Executive Summary

The Data Hub already covers the core governed workflow needed for its first release:

- Source registration, authorization, submission, staging, and provenance
- Source-of-record decisions and review
- Approved cross-walk rules and canonical SHA facts
- SHA account assembly, reconciliation, quality checks, and approval
- Derived indicators and release packages
- Disclosure clearance, publication governance, and audit trails
- Independent accounting rounds that can remain open concurrently

The main near-term enhancement identified by this comparison is structured metadata on the `AccountingRound` model. This records the purpose, scope, methodology, assumptions, and limitations of an accounting exercise in the same governed object as its selected inputs and outputs.

The following HAPT capabilities are intentionally not current priorities:

- Survey-based data collection, including respondent links and offline surveys
- Weighting survey or secondary data to extrapolate from incomplete coverage
- HAPT file migration and offline application workflows
- HAPT's large catalogue of configurable validation tables and reports, which belongs to a later implementation phase

## Reference

Primary reference:

- HAPT User Guide: `/home/nahom/Desktop/Health Financing/Docs/HAPT/User Guide - Health accounts production tool (HAPT).pdf`

Relevant HAPT sections:

| HAPT area | Guide pages |
| --- | ---: |
| User management and roles | 33-43 |
| Study management | 44-58 |
| Comments and document library | 59-64 |
| Study setup: currency, classifications, and preparation | 65-97 |
| Data collection and data sources | 98-111 |
| Surveys | 112-121 |
| Manual and secondary data entry | 122-134 |
| Double-count checking | 135-137 |
| Weighting | 138-162 |
| Mapping and split rules | 163-239 |
| Validation graphs, tables, and reports | 240-258 |

Current-product references are paths in this repository. They describe the implementation inspected for this comparison and are not claims that every HAPT screen must exist in the Data Hub.

## Comparison Matrix

| HAPT capability | Data Hub status | Evidence and interpretation |
| --- | --- | --- |
| Country and user access control | Covered, with a different scope model | `app/Http/Middleware/EnsureCountryScope.php`, policies, roles, permissions, and authorization audit records enforce the configured country boundary. HAPT assigns roles by country and, for some roles, by data-source type (pages 33-43). |
| Study/year workspace | Covered by accounting rounds and reporting periods | `app/Models/AccountingRound.php`, `app/Models/ReportingPeriod.php`, and `app/Services/AccountingRoundService.php` provide named rounds, periods, status, selected canonical inputs, and round-linked outputs. Unlike HAPT, multiple rounds may remain open for the same period by design. |
| Study finalization and locking | Partially covered | Rounds can be closed and closed rounds cannot be changed through the round service. Account and release statuses also provide approval gates. The Data Hub does not use HAPT's single-final-study-per-country/year rule because independent rounds are a product requirement. |
| Source registry and source metadata | Covered | `app/Models/DataSource.php` and the source submission and authorization workflows cover providers, sources, contacts, provenance, grants, submissions, and ingestion pipelines. HAPT describes source lists and source-level collection methods on pages 98-111. |
| Source data import and staging | Covered through a different workflow | The Data Hub uses governed submissions, immutable staged rows, validation, corrections, and replayable ingestion rather than HAPT's direct study-oriented Excel workflow. |
| Respondent surveys | Intentionally out of scope | HAPT provides editable survey labels, shared survey links, user-completed surveys, offline survey packages, and survey finalization (pages 112-121). The Data Hub will not support surveys as a data-source collection method. |
| Manual and secondary data entry | Partially covered by governed ingestion | The Data Hub accepts source submissions and staged data, then maps approved facts. HAPT supports direct manual rows and Excel secondary-data imports within a study (pages 122-134). The Data Hub's controlled submission boundary is intentional. |
| SHA mapping and cross-walk rules | Covered | `app/Models/SourceMappingRule.php`, `app/Services/CrossWalkService.php`, and the cross-walk workspace provide approved, retired, effective-dated rules and canonical-fact lineage. |
| Reusable mapping rules | Covered | Mapping rules are persisted and reusable. They include source identifiers, SHA dimensions, expenditure type, split ratio, split basis, effective dates, approval, and retirement state. The earlier recommendation to build a new reusable-rule system is withdrawn. |
| Split rules and split patterns | Partially covered | The current mapping rule supports a split ratio and split basis. HAPT has a separate country/study split-rule and split-pattern library that can be imported and reused (pages 163-239). No new library should be assumed necessary until the existing rule workflow is reviewed for actual round-to-round reuse needs. |
| SHA-boundary exclusions | Covered | `app/Models/SourceRowExclusion.php` and `CrossWalkService::createExclusion` provide an audited exclusion workflow for rows outside the SHA healthcare boundary, with an explicit ratio, rationale, evidence reference, and approval work. |
| HAPT donor/NGO double-count review | Not yet confirmed as equivalent | HAPT compares donor and NGO expenditures and allows users to exclude duplicated amounts with comments before and after mapping (pages 135-137 and 224-239). The Data Hub's SHA-boundary exclusion workflow is related but is not the same domain rule. The existing product should be reviewed before deciding whether an additional donor/NGO double-count capability is needed. |
| Weighting and extrapolation | Intentionally out of scope | HAPT supports NGO, employer, insurance, and provider weighting using counts, spending, coverage, or manual factors (pages 138-162). The Data Hub will not implement weighting unless the product scope changes. |
| Reconciliation and quality checks | Covered for the current product scope | `app/Services/ShaReconciliationService.php` and `app/Services/ShaAccountService.php` run account checks, preserve reconciliation results, record quality findings, and block approval for critical findings. |
| Currency and exchange-rate setup | Partially covered | The country catalogue provides a default currency, and source submissions record currency basis. HAPT stores study-specific currencies and exchange rates in Study Setup (pages 65-68). This is a candidate for accounting-round metadata if round-specific conversion choices are needed. |
| Preparation questions and financing-flow documentation | Not yet represented as structured round metadata | HAPT records policy questions and graphical financing flows in the Preparation sub-module (pages 83-97). The Data Hub currently has round name and description but not a structured preparation record. |
| Comments and document library | Partially covered through provenance and governance records | The Data Hub preserves source provenance, decisions, rationales, limitations, and audit events. HAPT additionally offers study-level discussion threads and uploaded documents (pages 59-64). This is not a first-release priority. |
| Validation graphs | Deferred | HAPT provides configurable mapping graphs and quality warnings (pages 240-246). The Data Hub has quality and reconciliation checks but richer graphs are planned for a later phase. |
| Standard and custom validation tables | Deferred | HAPT provides standard tables, custom cross-tables, synchronization, and Excel export (pages 247-255). This is a later analytics/publication phase. |
| Validation reports | Deferred | HAPT provides reports covering general information, classifications, data collection, double-counting, metadata, statistics, and split rules (pages 256-258). The Data Hub's release packages and release outputs are the current publication seam; a broader report catalogue is later work. |
| Study duplication and HAPT import | Out of scope unless separately required | HAPT can duplicate studies and import converted legacy `.ptstudy` files (pages 50-58). The Data Hub uses independent accounting rounds and governed source lineage instead of HAPT study migration. |
| Offline application and offline exports | Out of scope for the current comparison | HAPT supports an offline installation and offline survey/report workflows (pages 1-32, 112-121, and 256-258). The Data Hub is designed as a governed web application with reproducible records and controlled exports. |

## Key Findings

### 1. Accounting rounds are the right extension point

HAPT's study object collects the context needed to interpret a year's work: country, dates, currency, classifications, preparation questions, financing flows, and status. The Data Hub already has a stronger separation between:

- Reporting periods, which describe time boundaries
- Accounting rounds, which describe an analytical exercise
- Canonical facts, which are reusable normalized source facts
- Accounts and releases, which are round-scoped outputs

The missing piece is structured context on the accounting round itself. Adding this context would improve reproducibility without importing HAPT's single-study restrictions.

### 2. Existing exclusions should not be confused with HAPT double-counting

The Data Hub already supports an approval-controlled exclusion for valid source rows outside the SHA healthcare boundary. That is a useful and audited boundary decision.

HAPT's double-count feature addresses a different question: whether the same expenditure is reported by two linked sources, especially donors and NGOs. It compares records, selects amounts to exclude, and records comments explaining the decision. The report therefore treats HAPT-style double-count equivalence as requiring verification, not as either definitely missing or already complete.

### 3. Reusable mapping rules already exist

The Data Hub's approved mapping rules are reusable domain objects, not one-off UI actions. They preserve their effective period, expenditure type, split information, creator, approver, and retirement state. The product should avoid creating a second library concept unless users demonstrate a concrete reuse problem.

### 4. Weighting is not a gap for this product

Weighting is important in HAPT because HAPT collects sampled survey and secondary data and estimates totals for non-responding or unobserved entities. Since the Data Hub will not support surveys and will not implement weighting, this is a deliberate scope difference rather than an implementation defect.

## Recommended Near-Term Change

### Structured accounting-round metadata (implemented)

The current `AccountingRound` model contains:

- Name
- Description
- Country scope
- Status
- Creator
- Opened and closed timestamps
- Related reporting periods and selected inputs

The implementation adds explicit, validated fields for:

- `purpose`: why the round is being conducted
- `scope`: geography, periods, and included analytical boundaries
- `methodology_version`: SHA or application methodology reference
- `currency_basis`: reporting and presentation currency choice
- `exchange_rate_basis`: source or method used for conversion, where applicable
- `classification_versions`: classification snapshots used by the round
- `assumptions`: explicit analytical assumptions
- `limitations`: known coverage and data-quality limitations
- `preparation_notes`: policy questions, financing-flow notes, and other setup context

Verified classification versions are captured automatically when a round is created. Metadata can be edited while a round is open and has no SHA account; it is locked after closure or first account assembly. Metadata is stored on the round so it travels with its selected inputs and linked outputs.

The implementation uses first-class columns for user-authored fields and a JSON map for the classification-version snapshot. No general-purpose metadata object or revision subsystem is introduced.

## Deliberately Deferred or Excluded

The following should not be added as part of this comparison work:

- Survey links, respondent forms, offline survey packages, or survey finalization
- Weighting factors and extrapolation calculations
- HAPT legacy study import or `.ptstudy` migration
- A replacement for the existing reusable mapping-rule model
- A full HAPT-style validation-table and report catalogue
- Offline deployment of the Data Hub

Richer validation tables, charts, and reports remain planned for a later implementation phase.

## Suggested Follow-up Sequence

1. Implement and test accounting-round metadata.
2. Review the existing donor/NGO or related double-count requirements against the HAPT workflow before adding any new model.
3. Confirm that approved mapping rules are discoverable and reusable across accounting rounds.
4. Continue with the planned analytics and publication phase for tables, charts, and reports.

## Sources Consulted

- HAPT User Guide PDF cited above, especially pages 33-43, 44-97, 98-162, 163-239, and 240-258.
- `app/Models/AccountingRound.php`
- `app/Services/AccountingRoundService.php`
- `app/Models/ReportingPeriod.php`
- `app/Models/SourceMappingRule.php`
- `app/Services/CrossWalkService.php`
- `app/Models/SourceRow.php`
- `app/Models/SourceRowExclusion.php`
- `app/Services/ShaAccountService.php`
- `app/Services/ShaReconciliationService.php`
- `resources/views/pages/health-accounts/rounds/⚡index.blade.php`
- `resources/views/pages/data-ingestion/cross-walks/⚡index.blade.php`
- `resources/views/pages/data-ingestion/sources/decisions/⚡index.blade.php`
