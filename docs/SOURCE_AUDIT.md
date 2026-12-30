# Source Audit

## Scope and method
Legacy CodeIgniter source was treated as read-only. Inventory excludes dependency/runtime trees. This is a progressive static audit; no database connection, migration, import, or legacy code execution was performed.

## Batch 1: source structure
- `application/controllers`: 238 PHP files (including nested controllers)
- `application/models`: 155 PHP files
- `application/views`: 852 files
- `application/config`: 27 files
- `application/helpers`: 9 files
- `application/libraries`: 237 files
- `application/migrations`: 0 top-level migration files found
- Installation schema: `application/controllers/install/database.sql`, 196 CREATE TABLE statements
- Root also contains `backend`, `system`, `temp`, `backup`, and `uploads`; these were not recursively inventoried.

## Platform check
- Laragon PHP 8.3.33 works; Composer reports its CLI PHP as XAMPP PHP 8.2.12. Run composer with Laragon PHP explicitly (e.g. `php.exe composer.phar` / configure PATH) because backend requires PHP ^8.3.
- Laravel Artisan: 13.48.0. Sanctum ^4 present in composer requirements; vendor framework and app deps exist.
- Node 26.3.0, npm 11.16.0; frontend declares Next 16.5.3, React 19.3.1, TypeScript 5, Tailwind 4.3.3 and required requested libraries. node_modules and backend vendor existence confirmed.
- DB compatibility not actively tested to avoid touching any database. SQL schema dialect/engine and existing DB state require a reviewed, read-only inspection before migration design approval.

## Audit limitations / next batches
Controller and model filename inventories are captured in the workspace command history; methods, route bindings, view workflows, SQL columns/keys, gateways, cron and external integrations still require targeted batches. SQL upgrade scripts were not yet located. Exact dependency completeness and parity cannot be asserted from filenames alone.
