# Business Tariff Administration

Framework-free PHP 8.1+ module for ARBK/ATK business status normalization and municipal NACE classification. It follows the adjacent `e-transporti` application's PSR-4, PDO SQL Server, physical-route, migration, CLI-job, security, and visual conventions.

## Setup

1. Copy `.env.example` to `.env` only when defaults are unsuitable. Do not commit it.
2. Run `composer install`.
3. Run `php bin/migrate.php`.
4. Create the first administrator with `php bin/create-admin.php admin@example.test "Full Name" "a-long-password"`.
5. Run `php bin/sync-atk.php`, `php bin/sync-tariff-mappings.php`, then `php bin/classify-nace.php` after confirming `nace_list` is populated.
6. Open `http://localhost/arbk/auth/login.php`.

The development defaults work on both **ELI** and **ALTERNATOR** using
`localhost\sql2025`, database `ARBK`, and Windows authentication. No host-name
edit is needed when switching computers. See [working on two computers](docs/local-development.md)
for setup, shared folders, and machine-specific overrides.

General rules for developing, deploying and running e-ARBK (in Albanian): [docs/rregullat.md](docs/rregullat.md).
Production now runs on vps-grnk at https://biznes.kryeqyteti.net: see [docs/production-vps-grnk.md](docs/production-vps-grnk.md).

For production, use `public/` as the website document root and follow [docs/production-deployment.md](docs/production-deployment.md).
To deploy directly from GitHub on the CloudClusters Ubuntu server, use `deploy/deploy-from-github.sh` — see [docs/deploy-from-github.md](docs/deploy-from-github.md).

Production environment settings live in `/cloudclusters/arbk-env/.env`, outside
the application directory. The loader automatically uses this file when its
directory exists; local development can continue using the project-root `.env`.

For a fresh SQL Server schema/data deployment or a code-only release to an existing
database, use [the deployment bundle instructions](docs/deployment-bundle.md). The
shell launcher installs to `/cloudclusters/arbk`; code-only releases do not carry
database snapshots and apply pending migrations to the configured database.

Production operations include database-backed login throttling, `/health.php`, strict HTTPS/cookie configuration, `bin/preflight-production.php`, non-overlapping scheduled synchronization, and managed or SQL Server backup modes.

Password resets are sent through Microsoft Graph. Configure the Graph app-only
`Mail.Send` settings in the external production `.env`; see
[password reset deployment notes](docs/deployment-bundle.md#password-reset-email).

## Excel imports

Administrators can queue the full, women-owned, and closed-business XLSX exports from **Importet**. Only rows whose `Qyteti` value is exactly `Prishtinë` are imported. `bin/process-imports.php` processes the queue directly; the regular scheduler processes one queued workbook per run. The streaming reader keeps memory bounded, splits `NNNN-description` into `NACE_CODE_REG` and `NACEPERSHKRIMI`, and removes the leading sector letter/dash. Imports are deduplicated by business number and file SHA-256 and are fully audited.

Statuses such as `Pasiv-DD/MM/YYYY` are normalized into the `Pasiv` flag and `date_pasivizimit`, and also set `ATK_MBYLLUR=1`. Administrators and officials can manually edit the supported business fields from the business detail page; every update is validated and audited.

The business and NACE-classification lists can be exported to XLSX. Exports include the complete filtered result rather than only the current paginated page.

The migration is additive and does not add foreign keys to legacy master tables. Batch jobs are transactional and idempotent. Tariff mapping fills only empty master fields; existing manual values are not overwritten.

## Roles

- `ADMIN`: everything, including finance (invoices, payments, payment reports, annual invoicing), imports, users and email reports.
- `OFFICIAL`: register, business editing, units, classification, work permits, business portal access and appeals.
- `READ_ONLY`: register, details and exports.
- `BUSINESS`: the business portal only (own businesses, invoices, permits, appeals).

## Finance

See [the release notes](docs/release-notes-2026-10.md) and [the Low Level Design](docs/LLD-e-arbk.md). In short: annual jobs invoice every billable business and unit
(`BILLING_TARIFF_SOURCES`), invoices carry a UNIREF and are rendered on demand in Albanian, English or Serbian with previous debt and
total obligations, payments are entered manually or imported from the Finance Directorate's daily report, wrong payments are reversed
(storno) and every invoice change requires a comment that appears in the invoice history. Work permits are issued only to active businesses without debt.

## Tests

```bash
composer test        # PHPUnit
composer ui-check    # renders every screen with sample data and checks 360/768/1280 px layouts (needs Node + Playwright)
```

No initial password is stored in source. Use the CLI command to create accounts.

Administrators can also use **Përdoruesit** (`/admin/users/index.php`) to create
official, read-only, or administrator accounts, edit names/emails/roles, activate
or deactivate accounts, and set a new password. Passwords require at least 12
characters (maximum 72 bytes); leaving both password fields empty while editing
preserves the existing password. Changes are audited without storing passwords
in audit records. Administrators cannot deactivate or demote their own account.
This screen uses the existing `app_users` schema and requires no new migration.
