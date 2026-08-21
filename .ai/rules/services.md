---
paths:
  - app/Services/CrossWalkService.php
  - app/Services/ShaAccountService.php
---

# Services

## Rule effective dates must cover the data period, not the grant window
SourceMappingRule effective_from/effective_until are compared against the mapped DATA period (row period start-of-year) in mapRow(), and against the account period in ShaAccountService::assemble()'s whereHas('mappingRule'). Set them to cover the data year (e.g. 2024-01-01..2026-12-31), NOT the grant/authorization window. The default factory values (2024-01-01..2026-12-31) are the intended convention; the grant window dates in the DB caused rows to fail with "The mapping rule is outside its effective period."

## assemble() must read both short and alias ICHA dimension keys
CanonicalShaFact.icha_dimensions stored by CrossWalkService use SHORT ICHA keys ('HC', 'HP', 'HF', 'FS'), while the factory/tests used alias keys ('health_care_function' etc.). assemble() reads both via dimensionCode() ($dimensions['HC'] ?? $dimensions['health_care_function'] ?? null). Keep the short-key-first fallback so real mapped facts populate sha_account_rows.hc/hp/hf/fs; do not simplify back to alias-only reads.
