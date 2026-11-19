# Shared Data Foundation Restructuring

Status: Historical design. The current direction in issue #41 and ADRs 0003–0005 supersedes conflicting proposals below.

Terminology update: in this historical specification, “Warehouse” refers to the **data lake** and “Exchange” refers to the **data warehouse**. See `CONTEXT.md` for the canonical terminology.

## Purpose and agreed scope

Reorganize the Hub around reusable data, with NHA as its first downstream application rather than the organizing principle of the entire platform. Independence means explicit code boundaries and distinct UI modules within one Laravel application, not separate deployments.

The agreed product flow is:

**Data Warehouse → user-triggered Data Processing → Data Exchange → Applications**

Superseded: processing must use lake inputs, not existing Exchange datasets. Applications do not return their analytical results to the Exchange.

Retain one country per instance and the separation of observed and modeled evidence. There are no continuity or backward-compatibility requirements for this restructuring. This does not authorize deleting existing data or unrelated work.

## Module responsibilities

| Module | Owns | Boundary |
| --- | --- | --- |
| Data Warehouse | Source-assigned collection pipelines, connectors, source dataset collection, original material, dataset editions and versions | Accepts machine-readable data; excludes semantic transformations and document extraction |
| Data Processing | Manager-configured processing workflows, reusable mappings, transformations, runs, intermediate results, validation findings | All semantic transformations, including aggregation, occur here; users explicitly trigger runs |
| Data Exchange | Admitted processed dataset versions, dataset contracts, metadata, optional relationships, access-controlled discovery and consumption | Supports differing schemas; admission does not imply public availability or universal application compatibility |
| Applications | Application input requirements, purpose-specific decisions, analytical outputs and their governance | Consume Exchange datasets; retain results within the application |
| Administration/shared infrastructure | Identity, permissions, audit, file infrastructure and job infrastructure | Supports modules without absorbing their domain responsibilities |

Health Accounts owns accounting-specific source selection, allocations, reconciliation and balancing. Shared processing machinery may execute application-owned rules, but this does not transfer ownership of those decisions to the Exchange.

### Code boundaries

- Keep a single Laravel application with explicit module interfaces and ownership of writes.
- Use defined operations to access another module's capabilities, rather than manipulating its internal records directly.
- Share infrastructure where useful; keep domain decisions inside their owning module.
- Choose concrete namespaces, tables, storage formats and interface signatures during implementation design, following these boundaries and repository conventions.

## Collection and processing

Preserve the existing configurable, source-assigned collection experience. Advanced application managers configure pipelines; users execute the pipeline assigned to their source.

Collection fetches, parses and preserves source data. Move existing semantic operations, including geographic aggregation, into Data Processing. Do not initiate processing automatically after collection or when new inputs become available.

Accept spreadsheets and structured extracts that are readable but messy. Preserve original data, expose parsing previews, and identify structural problems. Reshaping belongs to processing. Unsupported or unreadable files cannot become ready datasets; PDFs and other documents requiring content extraction are outside scope.

The earlier proposal allowed processing workflows to combine Warehouse and Exchange dataset versions with reference data. The current target permits lake dataset inputs, not Exchange inputs; built-in standards are application capabilities outside the dataset lifecycle. Source-assigned ingestion pipelines are assembled from configured steps, whereas built-in processing pipelines are application-provided and explicitly executed.

Intermediate outputs remain associated with processing runs. Only deliberately selected outputs are submitted to the Exchange. A completed run can admit passing outputs directly where governance does not require separate review. Failed outputs remain available in the run with actionable findings.

## Dataset lifecycle

- **Series:** a continuing collection, such as a ministry's monthly budget extracts.
- **Edition:** a member with explicit coverage, such as March's extract.
- **Version:** an immutable revision of an edition; correcting March does not replace April.
- **Current selection:** an explicit selection, not simply the newest timestamp.

Run inputs identify exact dataset versions. Preserve the pipeline configuration, mapping versions, parameters, available processor/tool version information, validation findings and execution results needed to explain outputs.

New input versions flag dependent results as having updated inputs. Reruns remain user-triggered, create new output versions, and pass applicable admission or approval before replacing current selections. Historical results are not silently rewritten.

When source structure or meaning changes incompatibly, preserve the new Warehouse version and block affected processing until a manager resolves the mapping or contract. Do not silently infer equivalence between changed columns, units or currencies.

## Schema flexibility and interoperability

There is no universal binding data schema. Completely different dataset schemas may coexist in the Exchange.

Every dataset has a shared metadata envelope describing its fields, types, meaning, units where applicable, coverage, provenance and access conditions. This envelope does not prescribe shared data columns.

Each processing pipeline declares its output structure. Dataset-specific contracts govern admission. Each application separately declares the inputs it can use; managers configure mappings or processing to satisfy those requirements. A legitimate Exchange dataset need not have SHA classifications or be usable by NHA.

Relationships between specific dataset versions and fields are optional and explicit. Universal identifiers and automatic joins are not required. Processing workflows perform joins when needed.

Superseded: built-in supporting codes and standards do not follow the Warehouse/Exchange dataset lifecycle. Data Processing owns reusable mapping and transformation definitions. Applications own purpose-specific rules.

## Access and evidence governance

Exchange admission is distinct from publication. Provide a permission-aware catalogue and carry applicable source-use restrictions into derived datasets.

Track dependencies to identify Exchange datasets and application outputs affected by a withdrawal of authorization. Block uses no longer permitted by the withdrawal's scope, preserve permitted audit history, and flag affected application outputs for review. A routine correction is not a withdrawal.

Competing evidence can coexist. Shared processing must not impose an NHA-specific authoritative-source choice on every consumer. Purpose-specific choices remain traceable within their application.

## External tools

Support coexistence with established tools before considering retirement of built-in capabilities. Start with operator-mediated, version-specific file handoffs; do not assume public APIs, headless execution or unrestricted embedding rights.

### HAPT

HAPT is the WHO Health Accounts Production Tool. Its documented capabilities extend across preparation, mapping, allocation, double-counting management, validation and account production.

Route results according to the role HAPT performs:

- As a processing tool, it can produce prepared datasets submitted through a processing run to the Exchange.
- As an NHA production tool, it produces accounts imported into the Health Accounts application, not the Exchange.

The first integration must prove a narrow export/process/import handoff using verified input templates and output formats. Preserve exported inputs, returned artifacts, available tool version information and explicit records of manual or undocumented steps. Do not claim deterministic external replay where evidence is incomplete.

### OneHealth and other future products

Keep an integration seam for future modelling tools, but do not implement OneHealth equivalence or another full analytical engine in the first restructuring. OneHealth requires planning inputs and assumptions beyond expenditure datasets. Model outputs remain within their application and retain separate governance from observed evidence.

### Verified documentation and remaining feasibility work

- [WHO HAPT overview](https://www.who.int/teams/health-financing-and-economics/health-financing/expenditure-tracking/application-and-tools)
- [WHO HAPT training](https://www.who.int/teams/health-financing-and-economics/health-financing/expenditure-tracking/health-accounts-learning-corner/system-of-health-accounts-course/module-5--the-health-account-production-tool-(hapt))
- [WHO OneHealth overview](https://www.who.int/tools/onehealth)
- [Avenir OneHealth distribution](https://avenirhealth.org/software-onehealth.html)

Authoritative documentation supports file-based workflows, including HAPT Excel imports and study import. Exact supported templates and export formats still need verification against the chosen version and country setup. Public integration APIs, headless operation and software redistribution rights were not established by the investigation. Availability of free access does not establish an open-source licence.

The [HAPT handoff evidence and blockers](hapt-handoff-research.md) record the documented file paths and the outstanding access and artifact verification required before implementing adapters.

## User experience

Navigation exposes Data Warehouse, Data Processing and Data Exchange as distinct modules. An Applications grouping contains Health Accounts and other implemented products. Administration stays separate. This intentionally replaces the existing four-module navigation organization when implementation is approved.

Primary walkthrough:

1. A steward executes the collection pipeline assigned to a budget source.
2. The Warehouse preserves the input version and displays parsing/structural findings.
3. The steward explicitly initiates a manager-configured processing workflow.
4. The workflow validates and transforms inputs, exposing findings and outputs.
5. Passing outputs are admitted to the Exchange, with extra review only where required.
6. An authorized analyst discovers, previews and exports the dataset without an accounting round.
7. Health Accounts consumes compatible Exchange inputs through its own workflow.

During UI implementation, inspect `/design-system`, reuse the existing shell and components, and specify desktop/tablet/mobile behavior plus loading, empty, error and permission states. Preserve existing authentication/security behavior. Simplification means removing unnecessary cross-module accounting dependencies and repeated work, not hiding required governance decisions.

## Current implementation gaps

Read-only investigation found:

- `StageSourceSubmissionService` preserves source material and lineage: a useful Warehouse foundation, not an independent dataset lifecycle by itself.
- Collection adapters already support configurable acquisition and parsing, but include semantic aggregation before staging.
- `CrossWalkService` produces `CanonicalShaFact` and depends on accounting rounds, round-specific source decisions and ICHA mappings.
- Mapping execution and split tracking are coupled to source rows rather than independent, versioned processing runs.
- `ShaAccountService` assembles accounting outputs from existing canonical facts.
- `StatisticalReleasePackageService` is accounting-oriented, not a general Exchange admission boundary.
- Existing rules refer to `DatasetMapping`, but the investigation did not find its implementation. Do not treat that documented intent as an existing feature.

The concept note describes the target architecture; these findings must not be presented as evidence that a consumer-neutral Exchange is already implemented.

## Completion criteria

1. Existing source-assigned collection can execute without semantic transformation.
2. Processing is explicitly user-triggered and uses manager-configured workflows.
3. Selected outputs enter the Exchange with metadata, checks, access conditions and lineage.
4. Differently structured datasets coexist without adopting a common data schema.
5. A non-NHA user discovers, previews and exports permitted data without an accounting round.
6. Health Accounts consumes compatible Exchange data and retains its own outputs.
7. A verified HAPT file handoff respects processing-versus-application ownership.
8. Corrections preserve history, incompatible inputs block affected processing, and withdrawals restrict affected uses according to scope.
9. Module interfaces enforce ownership; UI and code both express the agreed module boundaries.

See [the phased backlog](restructuring-backlog.md). Approval of this consolidated design is required before implementation.
