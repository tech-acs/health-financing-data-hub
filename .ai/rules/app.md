---
paths:
  - 'app/**'
---

# App

## Approval authority comes from active assignments
Approval actions must resolve a current, unrevoked RoleAssignment containing the exact action. Spatie roles/permissions identify broad application access but must not independently authorize statistical approval.

## Source rows derive from preserved payloads
Source rows must be parsed from immutable staged payload bytes and retain a payload locator; do not accept manually entered source values. Every replay or transformation must re-check the current grant for exact concept, period, geography, grain, user, and operation scope.
