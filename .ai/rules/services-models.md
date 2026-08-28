---
paths:
  - 'app/Services/ShaReconciliationService.php,app/Models/ShaReconciliationCheck.php'
---

# Services Models

## Keep FS revenue reconciliation separate
Core current-expenditure checks compare HC x HF, HC x HP, and HP x HF only when comparable tuples exist. HF x FS revenue is a separate statement; revenue need not equal scheme expenditure and a surplus/deficit is not automatically a failure. Do not treat missing matrices as zero.
