---
paths:
  - 'resources/views/pages/**,resources/views/welcome.blade.php'
---

# Views

## Use shared public shell for public-facing pages
Public-facing presentation pages and the welcome page intentionally use `<x-public-layout>`. `<x-app-layout>` is reserved for authenticated backend/workspace pages.
