---
paths:
  - 'resources/views/components/layout/**,resources/js/app.js,app/View/Components/Layout/Sidebar.php'
---

# Layout

## Persist the application sidebar
Keep the application sidebar wrapped in Livewire @persist with wire:navigate:scroll. Sidebar release metadata may remain stale during SPA navigation because releases are infrequent; do not add refresh machinery solely for that data. Keep active-link and accessibility state client-synchronized because the persisted DOM is reused.
