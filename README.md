# Health Financing Data Hub

The Health Financing Data Hub is a country-scoped platform for collecting and governing health-financing data, processing datasets, producing health accounts, and publishing analytical outputs. It includes an authenticated backoffice and presentation modules for eligible evidence. Each installation serves one country; the country and initial administrator are selected during setup.

For domain terminology and product boundaries, see [CONTEXT.md](CONTEXT.md).

## Requirements

- PHP 8.3 or newer, with the extensions required by Composer dependencies
- Composer
- Node.js 22.13 or newer and npm
- SQLite (the default), or another database supported by Laravel

## Local setup

From the repository root:

```bash
composer install
npm ci
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --no-interaction
php artisan db:seed --no-interaction
npm run build
composer run dev
```

The commands above use SQLite. For another database, configure the `DB_*` values in `.env` and create the database before running migrations; skip the `touch` command. The default `DatabaseSeeder` loads reference data, roles, and permissions needed by the installer, but does not create an administrator.

Open `/setup` on the local development server (port 8000 by default) to select the country and create the first administrator. Once installation is complete, sign in to the backoffice. `composer run dev` starts the web server, queue worker, log viewer, and Vite development server; leave it running while developing.

Do not commit `.env` or put real ingestion API/SFTP credentials in the repository. Optional ingestion connections can be configured through the variables in `.env.example`.

## Development and tests

```bash
php artisan test --compact
npm run build
```

To populate a **disposable local database** with demonstration data and a demo administrator, run `php artisan db:seed --class=SampleSeeder --no-interaction` after migrating. This creates an instance and administrator, so use it instead of the `/setup` flow, not before it. See [TESTING.md](TESTING.md) for the demo credentials and workflow checklist. Do not use demo accounts or reset commands on a production database.

The health check is available at `/up`. The country-scoped product contract is available at `/api/v1/product-contract?country=<COUNTRY_CODE>` after setup.
