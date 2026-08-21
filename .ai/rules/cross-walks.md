---
paths:
  - 'resources/views/pages/data-ingestion/cross-walks/**'
---

# Cross Walks

## Cross-walk display precision via config, never casts
Numeric display in cross-walk views must use Number::format((float) $value, precision: ...) with the precision read from config, defined in the view's @php block. Do NOT change the decimal:8 casts on split_ratio/value to force display precision — storage stays precise (reconciliation tolerance 0.00001 and apportionment depend on it); format only at render time.
- Ratios (split ratio/basis): precision = config('health_financing.display.decimal_places', 3).
- Money (row values, canonical fact values): precision = config('health_financing.display.currency_decimal_places', 2). The same currency precision applies to SHA account rows/summaries and source-decision candidate value_snapshot displays across the app.
