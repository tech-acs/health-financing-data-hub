---
paths:
  - 'app/**'
---

# App

## Permissions are the capability source
Application capabilities, including statistical approval, must resolve from permissions granted by the user's active Spatie roles. RoleAssignment records provide country scope, validity, delegation, revocation, and audit history; their legacy action payload is not an authorization source.

## Source rows derive from preserved payloads
Source rows must be parsed from immutable staged payload bytes and retain a payload locator; do not accept manually entered source values. Every transformation must re-check the current grant for exact concept, period, geography, grain, user, and operation scope.
