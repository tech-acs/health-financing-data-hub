# Health Financing Data Hub

The Health Financing Data Hub is a country-scoped application for turning governed country evidence into health-financing accounts, analytical outputs, and audience-appropriate publications. It has a backoffice for governance and production work and a public/presentation side for consuming eligible evidence.

## Language

### Product Boundary

**Country-scoped instance**:
The application operates for one country at a time. The current instance is configured for Ethiopia, but the domain language is generic and does not assume Ethiopia-specific rules. Multi-country tenancy, aggregation, comparison, and ranking are future directions.

**Backoffice**:
The authenticated surface where source governance, statistical production, release governance, disclosure review, and editorial configuration are managed.
_Avoid_: administration, workspace (when naming the domain surface rather than the UI).

**Presentation module**:
A governed, audience- and purpose-specific consumer of eligible release evidence, such as the Policy Dashboard, Matrix Tables, Indicator Explorer, or National Reports.
_Avoid_: dashboard, portal, tracker (as umbrella terms).

### Source Governance

**Data lake**:
The repository responsible for collecting and retaining machine-readable source datasets, such as spreadsheets and database extracts, through configurable source-assigned collection pipelines. Collection excludes semantic transformations such as aggregation, which belong to Data Processing; documents requiring content extraction, such as PDFs, are outside its scope.

**Data warehouse**:
The shared repository of processed datasets with potentially completely different schemas, admitted against dataset-specific requirements rather than a single binding schema. Downstream products consume its datasets without returning their results to it; admission does not imply public availability, and access and inherited source-use restrictions remain applicable.

**Dataset series**:
A continuing collection of related dataset editions, such as a ministry's monthly budget extracts.

**Dataset edition**:
A member of a dataset series with explicit coverage, such as the budget extract for a particular month. Corrections produce versions of that edition rather than replacing editions for other periods.

**Dataset version**:
An immutable revision of a dataset edition, identifiable as an exact processing input or output. A correction creates a new version without rewriting previously consumed evidence.

**Dataset metadata envelope**:
The shared description of a dataset's schema, meaning, units where applicable, coverage, provenance, and access conditions. It does not prescribe shared data columns or a universal schema.

**Dataset contract**:
The declared structure, meaning, and dataset-specific requirements against which a dataset is checked. Warehouse admission establishes conformance to that contract, not suitability for every downstream application.

**Dataset relationship**:
An explicit, optional relationship between fields in particular dataset versions. It does not imply universal identifiers or automatic joins.

**Warehouse admission**:
Acceptance of a processing output that passes its configured dataset-specific checks and any required governance review. A successful user-triggered run may complete admission without a separate review where none is required.

**Application input requirements**:
The structure and meaning a downstream application requires from its input datasets. Managers configure mappings or processing pipelines to satisfy these requirements without imposing them on all warehouse datasets.

**Data Processing**:
The capability responsible for transforming datasets through configurable pipelines, including harmonization, validation, mapping, reconciliation, and aggregation. It can use multiple versioned inputs from the data lake and data warehouse, while purpose-specific analytical decisions belong to the relevant downstream product.

**Processing pipeline**:
A configured sequence of processing steps that produces outputs from dataset inputs, configured by advanced application managers for users to execute. Intermediate results are distinct from outputs deliberately submitted to the data warehouse.

**Processing run**:
One user-triggered execution of a processing pipeline against specified input versions, retaining its pipeline configuration, mapping versions, parameters, available processor versions, and execution and validation findings. Availability of new inputs does not automatically initiate a run.

**Reference dataset**:
A dataset used to interpret or relate other data, such as an organization register or classification list. It follows the same collection and admission lifecycle as other datasets and is distinct from the processing rules that map data to it.

**Downstream application**:
A product, such as Health Accounts, that consumes data warehouse datasets to produce its own analytical outputs. Its results remain outside the data warehouse.

**External processing tool**:
A tool used within a processing workflow to prepare datasets for the data warehouse. The same tool may instead serve a downstream application, in which case its analytical results belong to that application rather than the data warehouse.

**Harmonization**:
Processing that makes datasets compatible through aligned meanings, classifications, identifiers, or representations. It is one kind of data processing, not a synonym for all processing or for NHA production.

**Source owner**:
The organization responsible for providing or authorizing source evidence.
_Avoid_: source (when the organization is meant).

**Source system**:
The system, channel, or dataset series from which evidence originates.

**Source authorization grant**:
A governed statement of which source material may be accessed, staged, reviewed, transformed, retained, reused, or published.

**Source submission**:
A delivery of source material submitted for governed intake.

**Staged source**:
An immutable preserved representation of submitted source material accepted for processing.

**Source row**:
An individual record from staged source material before or during mapping and review.

**Source-of-record decision**:
A governed decision selecting the authoritative source for a concept and period while retaining competing or corroborating evidence without blending values.

**Canonical fact**:
Normalized analytical evidence produced from governed source material and retained with its lineage and quality context.

### Health Accounts

**Health Accounts Engine**:
The statistical accounting boundary that organizes governed evidence into health-expenditure accounts using the supported SHA 2011 concepts and classifications.
_Avoid_: HSA Engine, Health Satellite Account Engine (for the current product).

**Accounting round**:
A governed analytical exercise in which health accounts are assembled and reviewed.

**Reporting period**:
The canonical time interval being measured by an account or output.

**SHA account**:
A versioned account assembled from governed canonical facts for a defined scope and reporting period.
_Avoid_: account (when a round or account cell is meant).

**SHA account row**:
A multidimensional cell or record within a SHA account.
_Avoid_: account (when the cell is meant).

**ICHA**:
The controlled classification vocabulary used to organize health expenditure, including dimensions such as health-care functions (`HC`), providers (`HP`), financing schemes (`HF`), and scheme revenues or sources of funding (`FS`). Capital expenditure, disease, geography, and regional dimensions are governed extensions, not automatically available dimensions.

**Balancing adjustment**:
An append-only, provenance-stamped adjustment used to reconcile an account without mutating its source or mapped facts.

### Analytics

**Indicator contract**:
A versioned definition of an indicator's meaning, inputs, numerator, denominator, unit, period, calculation, quality rules, limitations, and dependencies.

**Derived indicator**:
An immutable value calculated from pinned, approved inputs according to an indicator contract.

**Domain gap**:
An explicit statement that the governed evidence or method needed for a requested domain is unavailable, insufficient, or not admitted.

**Valuation**:
The governed representation or calculation basis used to express an output, such as local currency, USD, percentage of current health expenditure, or percentage of GDP. Storage and derivation rules for GDP percentages remain an unresolved specification decision.

### Evidence and Publication

**Publishable evidence**:
Evidence that has passed the applicable quality, authorization, disclosure, release-eligibility, and approval gates for its audience and purpose.

**Statistical release package**:
The immutable governed publication unit containing approved accounts, indicators, dependencies, quality, methods, limitations, adjustments, provenance, scope, and approval context.

**Release package item**:
An approved account, indicator, or other governed output included in a statistical release package.

**Release output**:
An audience-neutral view or retrieval of evidence from a statistical release package. It may be inspected in the backoffice or rendered through a public/presentation surface.

**Disclosure clearance**:
An audience-specific decision determining whether an output may be exposed, suppressed, or safely generalized.

**Current**:
An explicit selection state for an artifact, such as the current approved release package. It does not mean newest by timestamp.

**Active**:
An artifact-specific state indicating that a configuration, grant, rule, or template is in force. It is not a synonym for current or approved.

**Approved**:
An artifact-specific governance state reached after the relevant review and authority checks. Approval of one artifact does not imply eligibility of its dependants.

**Published**:
An artifact state in which the artifact is available for its permitted audience, subject to scope and disclosure rules.

**Superseded**:
An artifact state indicating that a newer governed artifact has replaced it for current use while its identity and history remain preserved.

**Withdrawn**:
An artifact state indicating that consumption is no longer permitted because of a governance or evidence decision; its history is preserved.

**Report artifact**:
A generated document derived from a pinned template and eligible release evidence. It is distinct from the statistical release package and from the presentation definition.

### Audiences and Data Meaning

**Public audience**:
An unauthenticated audience permitted to consume only published, audience-cleared, public-safe outputs.

**Authenticated audience**:
An authorized user audience that may receive deeper approved evidence or lineage than the public audience, subject to permissions and disclosure decisions.

**Editorial configuration**:
Presentation and delivery configuration such as KPI curation, targets, narratives, branding, localization, templates, and export mappings. It may reference governed evidence but must not mutate statistical evidence.

**Unavailable**:
A meaningful state indicating that no permitted or adequate value can be supplied. It includes relevant cases such as missing, restricted, partial, incompatible, or uncleared evidence.

**Zero**:
A valid numeric value of zero. Unavailable, missing, restricted, or partial evidence must never be represented as zero.

**Observed evidence**:
Statistical or source-derived evidence representing reported or otherwise governed health-financing reality.

**Modeled or projected result**:
A future simulator output produced from a defined model and inputs. It is not observed evidence and must remain separately governed and labelled.

### Future Boundaries

**Simulator integration seam**:
A future boundary for connecting the Hub to an external modeling capability. The Hub does not currently provide modeling science or modeled results; the model is treated as a black box.

**Health Satellite Account**:
A possible future extension beyond the current SHA 2011 health-expenditure accounting boundary, especially production-side satellite-account outputs.

**Future platform direction**:
Continental or multi-country operation, real-time interoperability, claims and eLMIS source families, patient-level evidence, beneficiaries, outcomes, and broader analytical indicators are future directions unless separately governed and implemented.
