---
paths:
  - 'resources/views/components/ui/**'
  - 'resources/views/components/ui/*.php'
  - resources/views/components/ui/select.blade.php
---

# Ui

## UI field components merge caller class onto the root wrapper
x-ui.input, x-ui.select, x-ui.textarea and x-ui.checkbox apply the caller's `class` attribute to their root wrapper element (via `$attributes->only('class')->merge(...)`), NOT the inner control. That is how vertical spacing (`mt-5`), widths (`sm:max-w-xs`) and grid spans (`md:col-span-2`) are meant to be passed. Do not reintroduce merging `class` onto the control. Vertical rhythm uses explicit margins per child: the label carries `mb-1.5` and the hint/error footer carries `mt-1` — do not switch the wrapper back to `space-y-*` (it forces the same gap below every control).

## UI field components render hint/error footers conditionally
Every x-ui field control (input, select, textarea, icha-code-select, tag-input) renders a footer only when an error or hint exists. The footer uses <p class="mt-1 text-xs leading-5 ..."> with a tight 4px gap. Show errors with text-danger and role=alert; show hints with text-muted. Do not render an empty or invisible footer. Link the control to the footer via aria-describedby when an id is present.

## Use textSize for select control typography
The select component's `class` attribute belongs to the wrapper for layout. Use the constrained `text-size` prop (`xs` or `sm`) to override inner select typography without exposing arbitrary control classes.
