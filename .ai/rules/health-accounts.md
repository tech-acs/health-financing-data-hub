---
paths:
  - 'resources/views/pages/health-accounts/**'
---

# Health Accounts

## Assemble form scope and version derive from approved canonical facts
The "Assemble SHA account" form scope (period/geography) must derive from available upstream data, not hardcoded defaults: distinct (period, geography) tuples from CanonicalShaFact where the mapping rule is APPROVED. Account version auto-increments (sha-account-v{n} = existing accounts for the chosen scope + 1). When no approved facts exist, show the empty state instead of the form.
