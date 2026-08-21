---
paths:
  - 'resources/views/components/ui/**,resources/views/components/data/icha-code-select.blade.php'
---

# Data

## Render hint and error footers conditionally
Field components render a hint/error footer only when content exists. Do not reserve empty DOM height with min-h or invisible placeholders; top-aligned grid rows expand to the tallest field. Keep aria-describedby only when the footer exists.
