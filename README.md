# Laravel Data Workflows

An independent PHP CLI lab for evaluating data imports, synchronization and schema changes. All records are synthetic. No customer code, company records or production services are required.

## Reproduce locally

Use PHP 8.5 with pdo_mysql, Composer, and an isolated MySQL 8.3 instance bound to loopback. Create two disposable schemas named workflow55 and workflow55_test. Configure a local account with privileges restricted to these schemas. Tests recreate tables in workflow55_test. Never reuse an existing application database.

1. Run `composer install`, copy .env.example to .env and run `php artisan key:generate`.
2. Set APP_ENV=local, DB_CONNECTION=mysql, DB_HOST=127.0.0.1, DB_PORT=33555 (or your own local port), DB_DATABASE=workflow55 and your local credentials in .env. Use the array cache and sync queue. Leave DB_URL unset.
3. Run `php artisan migrate`. Start the mock separately from the repository root with `php -S 127.0.0.1:33556 scripts/mock.php`.
4. Run `php vendor/bin/phpunit`. For coverage set XDEBUG_MODE=coverage with Xdebug installed and add `--coverage-html storage/coverage --coverage-clover storage/coverage.xml --coverage-text`. The source filter is app/. Artisan command wiring and migrations are outside that percentage. The suite includes two Laravel starter tests. See tests/Feature/DataTest.php for the workflow checks.

## Import

The --fresh switch clears evaluations and import receipts in the disposable lab only. Rows contain employee, score and date. The fixture uses a deterministic score and cycle 1. The second argument sets the 1-based row with an impossible date. Zero means valid input.

```sh
php artisan lab:import 60000 32014 all --fresh
php artisan lab:import 60000 32014 batch --fresh
php artisan lab:import 60000 0 batch
php artisan lab:import 60000 0 batch
```

Expected database counts are 0, 59000, 60000 and 60000. File mode rolls back a dependent import. Batch mode commits independent 1000-row groups and continues after invalid groups. The repaired file is scanned again and only missing keys are inserted. An unchanged completed file short-circuits on its SHA-256 receipt. Existing evaluation keys are immutable in this demo. Use a separate update workflow for score revisions.

The reader accepts an optional UTF-8 BOM and strict ASCII numeric/date fields. A cross-batch ID set grows with unique IDs. SQL writes are bounded to one batch. The CLI generates a shared fixture path and is intended for serial imports. The log records the run, batch, row and error code. A database failure records the batch endpoint, which may differ from the offending row.

## API

```sh
php artisan lab:sync bad
php artisan lab:sync exhaust
php artisan lab:sync recover
php artisan lab:sync first
```

A 400 stops immediately. The exhausted sequence is 503, 429, timeout, 503. The recovery sequence is 503, 429, 200. A repeated 200 upserts the same property. A unique provider and external ID pair protects concurrent writers. Backoff starts at 50 ms, doubles after each transient failure, and accounts for Retry-After up to a 3 s local cap. HTTP requests run outside database transactions. Unit tests fake the transport and skip sleep.

## Schema

employees.id and cycles.id are referenced by evaluations.employee_id and evaluations.cycle_id. The second migration checks for duplicate pairs before creating uq_employee_cycle. Its down method drops only that constraint. Separate foreign key indexes retain referential integrity. The test suite exercises repeated migrations and the duplicate preflight.

## Measurement

Run scripts/benchmark.ps1 from the repository root in PowerShell 7. It repeatedly clears the isolated fixture using --fresh. Each size has two discarded warm-ups and 20 independent CLI invocations with Xdebug off. The timer includes file hashing, parsing, validation, lookup, inserts and commit. Fixture generation and the final count are excluded. Peak allocated PHP memory includes the bootstrapped application. JSON records include elapsed milliseconds, saved rows, count, peak MiB and rows per second. The 19th ordered sample is p95. Compare only within comparable hardware and background workloads.

The accompanying portfolio report includes raw runs and a checksum of the source archive. The December 2026 Windows run shared the machine with other tasks including PHPUnit on a separate schema. Some larger imports completed faster than smaller ones. These timings describe the observed environment only. Videos omit idle waiting. They illustrate separate fault-injection runs and are excluded from the benchmark.
