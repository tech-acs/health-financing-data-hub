---
paths:
  - 'resources/views/pages/health-accounts/**'
---

# Health Accounts

## Assemble form scope and version derive from approved canonical facts
The "Assemble SHA account" form scope (period/geography/grain) must derive from available upstream data, not hardcoded defaults: distinct (period, geography, grain) tuples from CanonicalShaFact where the mapping rule is APPROVED, exposed as dependent selects (availablePeriods -> availableGeographies -> availableGrains) with updatedPeriod/updatedGeography cascades. Account version auto-increments (sha-account-v{n} = existing accounts for the chosen scope + 1). When no approved facts exist, show the empty state instead of the form.
