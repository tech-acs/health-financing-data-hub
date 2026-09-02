---
paths:
  - 'resources/views/pages/**'
---

# Pages

## Use :href for URLs passed into child components from SFCs
Passing a URL into a child component (e.g. `<x-ui.button href="...">`) from a Livewire SFC must use the bound form `:href="route(...)"`, NOT `href="{{ route(...) }}"`. The SFC's `{{ }}` escapes once and the child component's own `{{ $href }}` escapes again, so any `&` in the URL becomes `&amp;amp;` and query params are lost. Single-param links work only by accident.

## Lowercase enum values before headline() for option labels
Status/enum option labels rendered with `Str::headline()` split ALL-CAPS enum values into spaced letters (`headline('DRAFT')` → `D R A F T`). Lowercase first: `str($status->value)->lower()->headline()` → `Draft`. Option `value` attributes keep the raw uppercase value since they drive `where('status', ...)` filters.

## Apply action visibility rules to desktop table final columns
For contextual actions in the final column of desktop data tables only: one available action stays visible inline; two actions stay inline unless one is clearly secondary, rare, or destructive, in which case only the primary remains inline; three or more actions expose only the top one or two priority actions inline and move the rest to <x-ui.action-menu> in original order. Never show more than two inline actions, never silently omit hidden actions, and do not make destructive actions the default visible action when a non-destructive alternative exists. This rule does not apply to mobile cards, page/card toolbars, forms, pagination, filters, tabs, navigation, or pipeline-step controls.
