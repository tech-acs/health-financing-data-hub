---
paths:
  - 'app/Services/CrossWalkService.php,database/seeders/IchaCodeListSeeder.php,app/Models/Icha*.php'
---

# Models

## Use verified SHA 2011 ICHA codes for mappings
Cross-walk mappings normalize to versioned SHA-2011 ICHA codes and reject unknown or non-selectable values server-side. HC, HP, HF, and the core FS branch are verified seed snapshots. The separate FS.RI memorandum branch is intentionally excluded from the source-of-funding list.
