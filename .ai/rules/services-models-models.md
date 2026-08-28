---
paths:
  - 'app/Services/ShaAccountService.php,app/Services/ShaReconciliationService.php,app/Models/CanonicalShaFact.php,app/Models/SourceMappingRule.php'
---

# Services Models Models

## Separate current and capital expenditure
Every new mapping must explicitly declare CURRENT or CAPITAL. CHE calculations use CURRENT only; detailed ICHA-HK classification is deferred. Legacy canonical facts may read an explicit expenditure_type retained in icha_dimensions during migration.
