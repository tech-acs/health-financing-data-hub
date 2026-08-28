---
paths:
  - 'app/Services/CrossWalkService.php,app/Models/SourceRow.php,app/Models/SourceRowExclusion.php'
---

# Models Models

## Use crosswalk exclusions for SHA boundary decisions
Valid staged rows outside the SHA healthcare boundary are resolved through audited crosswalk exclusions, not intake quarantine. Approved exclusions consume an explicit ratio and preserve the immutable source row.
