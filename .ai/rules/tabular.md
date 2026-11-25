---
paths:
  - 'app/Services/Processing/Tabular*.php,resources/views/pages/processing/tabular/**'
---

# Tabular

## Preserve exact tabular values
Tabular integer and decimal values are canonical strings, never PHP floats. Render them without float casts or Number::format. Booleans must display as true/false, and null values must retain their source_states companion. Preview and execution share strict conversion; any blocking finding prevents whole-candidate admission.
