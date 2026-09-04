## Important resources
- The source of truth from which all the specs and plans was derived is the OKF: /home/nahom/Documents/Health-Financing-Wiki
- The specs are here: /home/nahom/Documents/Health-Financing-Specs
- Historical issues/tickets from which the app was developed are here: https://github.com/amestsantim/health-financing-wiki/issues
- Current work is tracked in this repository's GitHub Issues: https://github.com/tech-acs/health-financing-data-hub/issues

## Agent skills

### Issue tracker

Issues live in GitHub Issues and are managed with `gh`. See `docs/agents/issue-tracker.md`.

### Triage labels

Use the repository's default canonical triage labels. See `docs/agents/triage-labels.md`.

### Domain docs

This is a single-context repository. See `docs/agents/domain.md`.


# Health Financing Data Hub UI Rules

These rules apply to all future product UI work in this repository.

## Before Implementing UI

1. Inspect `/design-system` before creating or changing product UI.
2. Reuse existing components under:
   - `resources/views/components/ui/`
   - `resources/views/components/layout/`
   - `resources/views/components/data/`
3. Use the application shell through `<x-app-layout>`.
4. Identify the module that owns the feature before adding navigation or page UI.
5. Do not replace or alter Jetstream authentication and security behavior to implement product UI.

## Visual Language

The product should feel like a modern, authoritative research and data platform:

- Calm, professional, editorial, and information-focused
- Clear typography and hierarchy
- Borders, spacing, alignment, and contrast before decoration
- Restrained radii and subtle elevation
- No unnecessary gradients, illustrations, animation, or heavy shadows
- No arbitrary colors, spacing, radii, or shadows when an existing token or component applies

Use the semantic tokens defined in `tailwind.config.js` and `resources/css/app.css`, including:

- `bg-background`
- `bg-surface`
- `bg-surface-muted`
- `text-foreground`
- `text-muted`
- `border-border`
- `bg-primary`
- `text-primary`
- `text-success`
- `text-warning`
- `text-danger`
- `text-info`

## Modules

The sidebar uses four product modules:

1. Data Ingestion
2. Health Accounts Engine
3. Analytics & Publication
4. Simulator

Module names are text-only section headings. Do not add icons to module headings. Navigation items may use icons.

Keep Administration in the separate System area unless the product architecture explicitly changes.

## Component Reuse

Prefer the existing components before writing raw Tailwind markup:

- `<x-ui.button>`
- `<x-ui.icon-button>`
- `<x-ui.input>`
- `<x-ui.select>`
- `<x-ui.textarea>`
- `<x-ui.checkbox>`
- `<x-ui.card>`
- `<x-ui.panel>`
- `<x-ui.badge>`
- `<x-ui.alert>`
- `<x-ui.empty-state>`
- `<x-ui.skeleton>`
- `<x-ui.status-indicator>`
- `<x-ui.icon>`
- `<x-data.table>`
- `<x-data.search-input>`
- `<x-data.filter-bar>`
- `<x-data.metric-card>`

Use `<x-ui.icon>` for interface icons. Do not introduce Unicode glyphs, emoji, or one-off inline icon markup for product controls.

Keep generic UI components separate from Health Financing-specific domain components. Add domain components under an appropriate domain namespace rather than adding domain concepts to generic UI components.

If an existing component is insufficient, explain why a new component or variant is needed and update `/design-system` when the pattern is reusable.

## New Ticket Expectations

Before coding, identify:

1. The owning module
2. Existing components to reuse
3. Any genuinely new component or variant required
4. Desktop, tablet, and mobile behavior
5. Required loading, empty, error, and permission states

Every new page should use the existing shell, page header, breadcrumbs where appropriate, and the established spacing and typography hierarchy.

Data-heavy pages should prioritize readable density, scannable metadata, provenance, status, sorting/filtering affordances, and an intentional mobile table strategy.

## Accessibility

Every UI change must include, where applicable:

- Semantic HTML landmarks and controls
- Visible keyboard focus states
- Accessible labels for inputs and icon-only buttons
- Keyboard-operable menus, dialogs, and expandable navigation
- `aria-current`, `aria-expanded`, and `aria-controls` where appropriate
- Status text in addition to status color
- Sufficient contrast
- Responsive touch targets
- Reduced-motion compatibility

## Visual Review

Compare new UI against `/design-system` before completing a ticket:

- Typography
- Color tokens
- Buttons and controls
- Cards and panels
- Badges and statuses
- Tables and metadata
- Empty, loading, and error states
- Icons
- Focus states
- Responsive behavior

## Validation

Before completing UI work, run the relevant checks:

```bash
npm run build
php artisan view:cache
php artisan route:list
php artisan test
git diff --check
```

If PHP files were modified, also run:

```bash
vendor/bin/pint --dirty --format agent
```

If static-analysis configuration is available, run the configured PHPStan/Larastan command and report unrelated pre-existing failures separately.

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application running on PHP 8.5. You are an expert with the Laravel ecosystem. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Always use `search-docs` before making code changes. Do not skip this step. It returns version-specific docs based on installed packages automatically.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists (settled decisions, non-obvious traps, standing constraints). Framework and package guidelines that only apply to specific paths (testing, frontend, components) also live there, under `.ai/rules/boost` — this is not just recorded decisions, it is load-bearing guidance you have not seen inline. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.
- Record durable rules with `record-rule` so the next agent or teammate inherits them instead of working them out again. Pass a `glob` (e.g. `app/Http/Controllers/**`), a short `title`, and a few-line `note`. Always use `record-rule`, never your native memory or notes tool — native memory is personal and session-scoped; only `.ai/rules` is shared with the team and persists in the repo.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Every change must be programmatically tested. Write a new test or update an existing test, then run the affected tests to make sure they pass.
- Run the minimum number of tests needed to ensure code quality and speed. Use `php artisan test --compact` with a specific filename or filter.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== livewire/core rules ===

# Livewire

- Livewire allow to build dynamic, reactive interfaces in PHP without writing JavaScript.
- You can use Alpine.js for client-side interactions instead of JavaScript frameworks.
- Keep state server-side so the UI reflects it. Validate and authorize in actions as you would in HTTP requests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

## Pest

- This project uses Pest for testing. Create tests: `php artisan make:test --pest {name}`.
- The `{name}` argument should not include the test suite directory. Use `php artisan make:test --pest SomeFeatureTest` instead of `php artisan make:test --pest Feature/SomeFeatureTest`.
- Run tests: `php artisan test --compact` or filter: `php artisan test --compact --filter=testName`.
- Do NOT delete tests without approval.

</laravel-boost-guidelines>

<!-- CODEGRAPH_START -->
## CodeGraph

In repositories indexed by CodeGraph (a `.codegraph/` directory exists at the repo root), reach for it BEFORE grep/find or reading files when you need to understand or locate code:

- **MCP tools** (when available): `codegraph_explore` answers most code questions in one call — the relevant symbols' verbatim source plus the call paths between them. `codegraph_node` returns one symbol's source + callers, or reads a whole file with line numbers. If the tools are listed but deferred, load them by name via tool search.
- **Shell** (always works): `codegraph explore "<symbol names or question>"` and `codegraph node <symbol-or-file>` print the same output.

If there is no `.codegraph/` directory, skip CodeGraph entirely — indexing is the user's decision.
<!-- CODEGRAPH_END -->
