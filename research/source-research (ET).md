# Ethiopian Source-System Integration Research

Research date: 2026-08-31

## Purpose

This research reviews Ethiopian source systems and documented integrations to determine whether the Health Financing Data Hub needs additional ingestion adapters beyond its current file parser, API pull, SFTP pickup, and aggregation adapters.

The live deployment currently registers five Ethiopian source systems:

- `IFMIS`: Integrated Financial Management Information System
- `IBEX`: Integrated Budget and Expenditure System
- `DHIS2`: District Health Information Software 2
- `ESS`: Ethiopian Statistical Service datasets
- `ETH_NHA`: Ethiopia National Health Accounts

The first-release specifications also admit ESS/national accounts, controlled surveys, GHED, IMF, World Bank, Eurostat, and donor reference data. Those sources do not all require operational source-system adapters.

## Executive Decision

The next operational adapter should be a **DHIS2 aggregate-data adapter**, accompanied by metadata and organisation-unit synchronization. The current generic API pull is not sufficient for reliable DHIS2 extraction.

The following should remain conditional or deferred:

- Oracle IFMIS and IBEX connectors: await bilateral interface specifications from Ethiopian system owners.
- DHIS2 Tracker, FHIR, and OpenHIM event adapters: defer until individual-level or real-time operational exchange is admitted.
- Shared SDMX adapter: implement when automated IMF, OECD, or Eurostat reference ingestion begins.
- DDI and statistical survey support: implement when original ESS or DHS survey packages are admitted.
- Shared OData v4 adapter: implement only when WHO GHO or Global Fund automation is admitted.
- IATI semantic adapter: implement only if donor transaction data becomes an admitted automated source.

## Current Adapter Coverage

The application currently provides:

- `api_pull`: static HTTP acquisition using deployment-managed connections, supporting Bearer, Basic, and custom-header authentication plus expected response media-type validation.
- `sftp_pickup`: governed retrieval from a configured SFTP disk.
- `file_parser`: CSV, JSON, and XLSX decoding into normalized source records.
- `aggregation`: optional geographic roll-up with transformation lineage.

Manual fallback and external references already use the common governed source-submission envelope and can use preserved file or payload intake. They do not require separate transport adapters at this stage.

## DHIS2 / HMIS

### Official interface behavior

DHIS2 documents a RESTful Web API for data values, metadata, analytics, and Tracker operations. The aggregate-data endpoint is `/api/dataValueSets`.

The official Web API documentation describes:

- JSON, XML, CSV, and ADX data-value-set formats.
- Extraction by dataset, data element, period, date range, and organisation unit.
- Incremental extraction using `lastUpdated` and `lastUpdatedDuration`.
- Soft deletion reporting with `includeDeleted=true`.
- Identifier schemes using UID, code, name, or unique attributes.
- Large imports and exports split by dataset, period, data element, or organisation unit.
- Asynchronous imports with task-status endpoints.

The complete aggregate observation identity includes:

```text
data element + period + organisation unit
+ category option combination + attribute option combination
```

The existing `api_pull` adapter performs a single configured GET request. It does not implement DHIS2 watermarks, deletion handling, metadata synchronization, partitioning, or DHIS2 natural-key preservation. A dedicated aggregate adapter is therefore justified.

### DHIS2 adapter requirements

The adapter should support:

1. Personal Access Tokens using `Authorization: ApiToken <token>`; OAuth 2 and HTTPS Basic authentication may be supported where required by the deployment.
2. Dataset and organisation-unit metadata discovery.
3. Organisation-unit hierarchy and code synchronization.
4. Stable mapping to Ethiopia's Master Facility Registry and the hub's geography model.
5. Incremental reads using timestamp watermarks with overlap and deterministic deduplication.
6. `includeDeleted=true` and explicit handling of deleted observations.
7. Request partitioning by period, dataset, data element, and organisation-unit hierarchy.
8. Response-size limits, retry handling, and local validation when upstream constraints are ignored.
9. Preservation of DHIS2 identifiers, category combinations, attribute combinations, import timestamps, and source endpoint metadata.

### Aggregate, analytics, and Tracker modes

These are separate ingestion modes even when they share an HTTP client:

- Aggregate values provide source observations suitable for downstream mapping.
- Analytics returns server-calculated multidimensional results and should not silently replace raw observations.
- Tracker returns individual-level entities, enrollments, events, and relationships and requires a graph-aware data model.

For the first release, start with aggregate values and metadata. Add Analytics only when a defined DHIS2 indicator is an accepted source. Add Tracker only for an explicitly admitted individual-level use case.

### Ethiopia evidence

Ethiopia's national HMIS uses DHIS2 at large scale. A 2025 DHIS2 report describes use across approximately 30,000 facilities and more than 120 million people. Ethiopia also has a documented Master Facility Registry to DHIS2 integration.

The published case study describes this architecture:

```text
Ethiopian MFR -> HAPI FHIR -> OpenHIM mediator -> DHIS2 Connector App
```

The implementation used:

- Initial bulk synchronization.
- Daily incremental synchronization.
- Facility identifier reconciliation and manual validation.
- Push and pull mechanisms.
- Queues, error handling, status tracking, and detailed logs.
- Approval workflows for sensitive facility changes.

This is strong evidence for reusable DHIS2, FHIR, and OpenHIM seams, but it does not mean all three need to be implemented in the first release. For the Health Financing Data Hub, DHIS2 should supply service and facility context, not be assumed to contain financial transactions or National Health Accounts expenditure data.

### DHIS2 event hooks

DHIS2 Event Hooks can send metadata and scheduler events to webhooks, JMS, or Kafka. DHIS2 documents delivery as best effort with no guarantee. Therefore event hooks should be used as a low-latency trigger for a subsequent authoritative API pull, not as the sole source of ingestion state.

## IFMIS / Treasury and IBEX

### Documented Ethiopian landscape

The Ethiopian Ministry of Finance describes IFMIS as Oracle E-Business Suite with nine modules:

- Public sector budgeting
- Cash management
- Accounts receivable
- Accounts payable
- General ledger
- Purchasing
- Inventory
- Fixed assets
- Payroll

The Ministry also describes:

- A unified chart of accounts incorporating GFS 2001 and COFOG.
- Multiple ledgers on the same server.
- Programme-based budgeting.
- Procure-to-pay processing.
- Donor-funds management.
- Interfaces with banks, DMFAS, and customs and revenue systems.
- Rollout to federal public bodies and branch offices.
- Ongoing report customization and interfacing.

PEFA Ethiopia 2019 reports both Oracle IFMIS rollout and extensive IBEX online coverage. It also records a link between personnel and payroll databases through IFMIS and plans for IBEX payroll rollout to woredas. Ministry of Health resource information was collected and reported by funding source, separately from the general PFM system.

### Adapter decision

There is evidence of many operational interfaces, but no public source establishes Ethiopia's actual enabled interface contract. The following remain unknown:

- Oracle EBS release and enabled responsibilities.
- Authoritative database views or report extracts.
- Whether access is through read-only SQL views, BI Publisher, SOAP, REST, XML Gateway, or files.
- IBEX database versions and site-package formats.
- Central versus regional database topology and consolidation packages.
- Incremental-update fields and correction behavior for closed periods.
- Bank file formats and whether ISO 20022 is actually used.
- Production status and endpoints for e-GP, payroll, DMFAS, and customs interfaces.

Do not build speculative Oracle, IBEX, bank, DMFAS, payroll, procurement, or ISO 20022 adapters. Continue to accept governed CSV/XLSX exports through file or SFTP intake. Once the Ministry or IFMIS project office provides an interface specification, implement separate source profiles for Oracle IFMIS and IBEX because their rollout and extraction semantics differ.

The likely future IFMIS/IBEX profiles should preserve:

- Government level and institution.
- System and deployment version.
- Fiscal period and accounting period.
- Fund, programme, functional, economic, and administrative classifications.
- Voucher, commitment, payment, supplier, payroll, and consolidation identifiers where permitted.
- Extract timestamp, source system, closed-period status, and correction lineage.

In-year IFMIS extracts should be reconciled against annual accounts. Procurement data should not be reconstructed from ledger payments alone.

## ESS, Surveys, and National Accounts

The Ethiopian Statistical Service catalogue contains surveys, population, household, agriculture, social, business, and related statistical material. Examined records commonly advertise CSV, Excel, or occasional JSON formats, but declare `api_access:false`. No stable public ESS StatBank API, SDMX endpoint, PXStat endpoint, or reliable download contract was identified.

Decision:

- Use validated official CSV/XLSX files through generic file or SFTP intake.
- Do not automate against the StatBank application's embedded web catalogue.
- Treat each dataset as a labelled, versioned reference or source submission.
- Add a source profile for sheet names, headers, units, geography, period, and official release identity.

Original survey microdata may use Stata `.dta`, SPSS `.sav`, SAS `.sas7bdat`, flat ASCII, dictionaries, and DDI metadata. If such data is admitted, add:

- A DDI 2.5 metadata parser.
- A survey-package profile preserving study identity, DOI, producer, sponsor, universe, sampling, collection dates, access conditions, files, variables, code lists, and missing-value definitions.
- Access and licensing controls for restricted microdata.

These are format and metadata capabilities, not ESS-specific transport adapters.

## External and Donor Reference Sources

### WHO GHED

WHO GHED provides an official bulk XLSX download and should remain a labelled, versioned reference input. Generic HTTP download plus XLSX parsing is sufficient. Add only a GHED profile for indicators, sheets, units, geographies, release version, and reported-versus-estimated data type.

Source: [WHO GHED indicator download](https://apps.who.int/nha/database/Home/IndicatorsDownload/en)

### World Bank Indicators

The World Bank Indicators API provides public JSON with page, total, per-page, source, and last-updated metadata, as well as bulk ZIP/CSV downloads. Generic paginated API or bulk-file ingestion is sufficient. Add a reference profile for indicator codes, units, source IDs, and update dates.

Source: [World Bank Indicators API documentation](https://datahelpdesk.worldbank.org/knowledgebase/articles/889392-about-the-indicators-api-documentation)

### IMF and OECD

IMF WEO and OECD development-finance data expose SDMX 3.0 structures and observations. A shared SDMX adapter is justified for:

- Dataflow, DSD, codelist, and constraint discovery.
- Positional dimension keys.
- SDMX-JSON, SDMX-ML, Generic XML, and SDMX-CSV.
- Observation status and source attributes.
- Dataflow, DSD, and codelist version preservation.
- Local period filtering and response-size safeguards.

The IMF API was observed to ignore tested `startPeriod`, `endPeriod`, and CSV-format parameters in one WEO request. The adapter must therefore validate and filter responses locally. OECD endpoints differ by dataflow, so base URLs must be configurable.

Sources:

- [IMF SDMX API](https://api.imf.org/external/sdmx/3.0/)
- [OECD SDMX dataflows](https://sdmx.oecd.org/public/rest/v1/dataflow/OECD.DCD.FSD/DSD_CPA@DF_CRS_CPA/1.4?references=all)

### Eurostat

Eurostat provides a Statistics API, SDMX 2.1 and SDMX 3.0 endpoints, TSV, SDMX-CSV, SDMX-ML, and bulk files. A shared SDMX adapter can cover direct API use. A JSON-stat parser is required if the Statistics API is used because it reconstructs dense or sparse cubes from ordered dimensions, categories, values, and status flags.

Eurostat data is latest-state data and can be updated frequently, so each intake must be snapshotted with retrieval time and upstream version information. Eurostat is a reference source, not an Ethiopian normative source.

Sources:

- [Eurostat API introduction](https://ec.europa.eu/eurostat/web/user-guides/data-browser/api-data-access/api-introduction)
- [Eurostat SDMX 2.1](https://ec.europa.eu/eurostat/web/user-guides/data-browser/api-data-access/api-detailed-guidelines/sdmx2-1)
- [JSON-stat format](https://json-stat.org/format/)

### Global Fund and OData

The Global Fund Data Service exposes a public OData v4 service. Its OpenAPI specification documents `$top`, `$filter`, `$orderby`, `$expand`, `$skip`, and `$count` behavior. Ethiopia is represented as a recipient geography, and grant records expose amounts, dates, currencies, disease areas, and IATI identifiers.

A shared OData v4 adapter is justified if this source is automated. It should support `$metadata`, continuation links, query limits, and source-specific entity profiles. Generic XLSX download remains an acceptable alternative for reference intake.

Sources:

- [Global Fund OData root](https://fetch.theglobalfund.org/v4.2/odata/)
- [Global Fund OpenAPI specification](https://fetch.theglobalfund.org/swagger/v4.2/swagger.json)

### IATI

IATI provides activity, transaction, budget, planned-disbursement, organisation, sector, recipient-country, currency, and classification data. Its hierarchy and semantics are not equivalent to a flat CSV response. If donor transaction data is admitted for automated ingestion, it warrants an IATI semantic adapter. Generic HTTP transport remains reusable underneath it.

Source: [IATI Datastore API](https://iatistandard.org/en/iati-tools-and-resources/iati-datastore/how-to-use-the-datastore-api/)

## Adapter Decision Matrix

| Source or capability | Transport/format evidence | Recommendation |
|---|---|---|
| DHIS2 aggregate values | REST Web API, data-value sets, incremental filters, deleted values | Implement dedicated DHIS2 aggregate adapter |
| DHIS2 metadata and facilities | Metadata API, organisation-unit hierarchy, identifier schemes | Implement companion synchronization capability |
| DHIS2 Analytics | Multidimensional server-calculated results | Conditional separate mode |
| DHIS2 Tracker | Entity, enrollment, event, relationship graph | Defer until individual-level use case |
| OpenHIM event input | Webhooks, queues, mediators, best-effort hooks | Defer; use as transport/profile first |
| FHIR | HAPI FHIR and national interoperability deployments | Defer to a distinct adapter when FHIR resources are admitted |
| Oracle IFMIS | Multiple documented interfaces, no public Ethiopian contract | Wait for bilateral specification; use file/SFTP now |
| IBEX | Distributed and consolidated financial system, no public extract contract | Wait for bilateral specification; use file/SFTP now |
| ESS StatBank | File formats advertised, `api_access:false`, no stable API found | Generic validated file intake only |
| ESS/DHS survey packages | DDI, Stata, SPSS, SAS, dictionaries | Add DDI/survey profile if admitted |
| WHO GHED | Official XLSX bulk download | Generic bulk file plus GHED profile |
| World Bank Indicators | Paginated JSON and bulk ZIP/CSV | Generic API/file plus reference profile |
| IMF/OECD | SDMX 3.0 | Shared SDMX adapter |
| Eurostat | SDMX, JSON-stat, TSV, bulk | Shared SDMX and optional JSON-stat adapters |
| Global Fund | OData v4 and XLSX downloads | Shared OData adapter or generic bulk file |
| IATI | Hierarchical donor activity and transaction semantics | Dedicated semantic adapter if admitted |

## Bilateral Discovery Checklist

Before implementing IFMIS or IBEX connectors, obtain:

1. System and database versions by government level.
2. Central, regional, and site database topology.
3. Approved export, report, database-view, or service interface.
4. Transfer-package format and naming conventions.
5. Voucher, institution, fiscal-period, payment, and consolidation identifiers.
6. Incremental-update fields and closed-period correction behavior.
7. Enabled Oracle REST, SOAP, XML Gateway, BI Publisher, or open-interface services.
8. Bank instruction, acknowledgement, rejection, return, settlement, and statement formats.
9. DMFAS, e-GP, payroll, and customs exchange directions and frequencies.
10. Sensitive-data restrictions, aggregation rules, and permitted retention.

## Sources

- [Ethiopia Ministry of Finance: IFMIS](https://www.mofed.gov.et/programmes-projects/ifmis/)
- [PEFA: Ethiopia 2019](https://www.pefa.org/node/161)
- [DHIS2 Web API 2.43: Data](https://docs.dhis2.org/en/develop/using-the-api/dhis-core-version-243/data.html)
- [DHIS2 Web API 2.43: Event Hooks](https://docs.dhis2.org/en/develop/using-the-api/dhis-core-version-243/event-hooks.html)
- [DHIS2: Enhancing Healthcare Performance in Ethiopia Using DHIS2](https://dhis2.org/enhancing-healthcare-in-ethiopia-using-dhis2/)
- [Bushira et al.: Ethiopia MFR-DHIS2 interoperability case study](https://pmc.ncbi.nlm.nih.gov/articles/PMC12667255/)
- [Ethiopian source-system evidence and pilot-country sources](https://github.com/amestsantim/health-financing-wiki/blob/main/references/pilot-country-data-sources.md)
- [Health Financing Wiki: Ingestion and Transformation Pipeline](https://github.com/amestsantim/health-financing-wiki/blob/main/system/data-architecture.md)
- [World Bank Indicators API documentation](https://datahelpdesk.worldbank.org/knowledgebase/articles/889392-about-the-indicators-api-documentation)
- [WHO GHED indicator download](https://apps.who.int/nha/database/Home/IndicatorsDownload/en)
- [IMF SDMX API](https://api.imf.org/external/sdmx/3.0/)
- [OECD SDMX dataflows](https://sdmx.oecd.org/public/rest/v1/dataflow/OECD.DCD.FSD/DSD_CPA@DF_CRS_CPA/1.4?references=all)
- [Eurostat API introduction](https://ec.europa.eu/eurostat/web/user-guides/data-browser/api-data-access/api-introduction)
- [Eurostat SDMX 2.1](https://ec.europa.eu/eurostat/web/user-guides/data-browser/api-data-access/api-detailed-guidelines/sdmx2-1)
- [JSON-stat format](https://json-stat.org/format/)
- [Global Fund OData root](https://fetch.theglobalfund.org/v4.2/odata/)
- [Global Fund OpenAPI specification](https://fetch.theglobalfund.org/swagger/v4.2/swagger.json)
- [IATI Datastore API](https://iatistandard.org/en/iati-tools-and-resources/iati-datastore/how-to-use-the-datastore-api/)
