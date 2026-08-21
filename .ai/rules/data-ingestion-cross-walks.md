---
paths:
  - 'app/Models/**,app/Services/**,resources/views/pages/administration/authorization-grants/**,resources/views/pages/data-ingestion/cross-walks/**'
---

# Data Ingestion Cross Walks

## DataSource is the operational ownership boundary
DataSource is the primary parent for authorization grants, submissions, ingestion pipelines, and reusable cross-walk rules. SourceOwner/DataProvider remains provenance and accountability metadata derived through DataSource; do not add a competing provider selector to operational workflows. Dataset-specific mapping execution belongs to DatasetMapping.
