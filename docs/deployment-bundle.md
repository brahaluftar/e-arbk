# ARBK deployment bundle

> **Historical (CloudClusters, retired 2026-11-22).** Production now runs on vps-grnk (nginx, CloudPanel) at
> `https://biznes.kryeqyteti.net`; see [production-vps-grnk.md](production-vps-grnk.md). Kept for reference only.

## Paths and first deployment

- Application root: `/cloudclusters/arbk`.
- Public document root: `/cloudclusters/arbk/public`.
- Protected environment file: `/cloudclusters/arbk-env/.env`.
- Private extracted package: `/cloudclusters/arbk-deployments/VERSION`.
- Persistent workbooks/logs: `/cloudclusters/arbk/shared/imports` and `shared/log`.
- Application releases: `/cloudclusters/arbk/releases/VERSION`; `current` selects the active release and `public` points at `current/public`.

Upload the ZIP, its `.sha256` file and `deploy-arbk.sh` to `/cloudclusters/` using
SFTP/SSH. The ZIP contains business data, user password hashes and audit history;
keep it outside every public document root and do not publish it in GitHub.
Passwords are preserved as hashes, so existing application logins continue to work.

Before first deployment:

1. Create `/cloudclusters/arbk-env` and upload the completed production environment
   configuration as `.env`. A workstation file such as `arbk-prduction.env` must
   be renamed to `.env` on the server. It is deliberately not bundled.
2. Use a dedicated ARBK SQL database and SQL login with schema/data creation
   permissions. Set `DB_TRUSTED_CONNECTION=false`, the production SQL host,
   database, username/password, encryption settings and a unique `APP_KEY`.
   `APP_ENV=production`, `APP_URL=https://biznes.kryeqyteti.net`, and
   `FORCE_HTTPS=true` are required. Do not use the e-aplikimet database.
3. Enable PHP 8.1+ with `pdo_sqlsrv`, `mbstring`, `openssl`, `zip`, `xmlreader`,
   `xmlwriter`, `simplexml`, and `zlib` for both CLI and PHP-FPM. Production Composer
   autoload files are bundled, so Composer/network access is not needed on the server.
   Password reset requires outbound HTTPS access to Microsoft identity and Graph endpoints.
4. Run from the CloudClusters root terminal. The script defaults to FPM account/group
   `www-data`; set `WEB_USER` and `WEB_GROUP` if your pool uses different accounts.
   It gives that group read access to the protected environment file and ownership
   of ARBK's shared runtime directories only. No environment file is overwritten.

For an existing **empty** database:

```bash
bash /cloudclusters/deploy-arbk.sh /cloudclusters/e-arbk-VERSION.zip deploy
```

To create the configured database too, when the SQL login has permission:

```bash
bash /cloudclusters/deploy-arbk.sh /cloudclusters/e-arbk-VERSION.zip deploy --create-database
```

If the provider does not grant CREATE DATABASE, create the empty database in its
control panel and use the first command. The database name comes from the external
environment file; the package does not contain production credentials.

## Separate commands

```bash
bash /cloudclusters/deploy-arbk.sh /cloudclusters/e-arbk-VERSION.zip check
bash /cloudclusters/deploy-arbk.sh /cloudclusters/e-arbk-VERSION.zip install
bash /cloudclusters/deploy-arbk.sh /cloudclusters/e-arbk-VERSION.zip database-import --create-database
bash /cloudclusters/deploy-arbk.sh /cloudclusters/e-arbk-VERSION.zip database-verify
bash /cloudclusters/deploy-arbk.sh /cloudclusters/e-arbk-VERSION.zip migrate
bash /cloudclusters/deploy-arbk.sh /cloudclusters/e-arbk-VERSION.zip activate
```

`database-import` is the explicit schema/data transfer command. It checks every
transfer file's SHA-256, creates all 14 application tables, sequence, defaults,
indexes, primary/unique/foreign keys, check constraints and `v_business_master`.
Rows are imported in batches using typed OPENJSON and a single transaction.
IDs, GUIDs, Unicode, decimals, floats, timestamps and password hashes are retained;
rowversion values are generated anew. Row counts and canonical content hashes are
checked before commit. A failed import rolls back schema and data (a newly created
database itself may remain empty). Repeating the same snapshot skips import using
a database ledger; any other populated target is refused. Nothing truncates,
deletes, merges into, or drops an existing production database.

`database-verify` compares against the initial snapshot; it is expected to report
differences after legitimate user edits, logins, imports or scheduled jobs.
`activate` runs production preflight and then switches only ARBK's current release.

## Password reset email

The login page includes a password-reset request. The app returns the same confirmation
whether or not an active account uses the submitted address. Reset tokens are random,
stored only as SHA-256 hashes, expire after `PASSWORD_RESET_TTL_SECONDS`, and are
single-use. Requests are rate-limited by email and IP using the configured login limits.

Register an application in Microsoft Entra ID and grant the Microsoft Graph
**application** permission `Mail.Send`, with tenant admin consent. Restrict the app
to the approved sender mailbox using your Exchange application access policy or
application RBAC. Set `GRAPH_TENANT_ID`, `GRAPH_CLIENT_ID`, and
`GRAPH_CLIENT_SECRET` in `/cloudclusters/arbk-env/.env`; keep the client secret out
of Git and deployment ZIPs. `GRAPH_SENDER_MAILBOX` defaults to
`no-reply@kryeqyteti.net`. `GRAPH_BASE_URL` is restricted to Microsoft Graph;
the base URL and timeout have safe defaults. Full snapshots include reset-token
table schema but never transfer active reset tokens.

The code-only release includes migrations `0013_password_reset_tokens.sql` and
`0014_user_auth_version.sql`. Run the usual `deploy` or `migrate` command to install
them before enabling password resets; the auth-version migration revokes existing
sessions after an account password is reset.
The local root `.env` is ignored by Git and is never packaged; the committed
`.env.example` and `.env.production.example` are templates only.

## Dashboard financial indicators

The admin dashboard estimates potential tariff income for active businesses only.
For each business it uses `tarifa_me_lirim`, then `NACE_REG_TARIFF`, then the
active classification tariff snapshot. Businesses without any of those values are
counted separately. These are indicative tariff values, not collected or accrued
accounting income. Invoices and payments recorded through the admin finance page
populate the corresponding totals; existing history must be entered/imported before
those figures are complete. The estimated uninvoiced balance uses current tariff
fields and active businesses, so it is not a historical tariff reconstruction.
Invoices are unique per business and fiscal year; payment entries are audited,
can be partial, and cannot exceed the invoice balance. The yearly paid total follows
payment dates in that calendar year, while unpaid balance follows invoices issued
in the selected fiscal year.

## Data selection

Full rows from `ARBK_LIST`, `ATK_LIST`, `NACE_LIST`, `app_users`,
`business_atk_status`, `business_nace_assignments`, `audit_log`,
`business_import_runs`, `business_import_staging`, `schema_migrations`,
`business_invoices`, and `business_invoice_payments` are included.
`login_rate_limits` and `password_reset_tokens` are created empty so workstation
lockouts and active reset links do not move to production. The three original
completed-import XLSX files are included with their checked hashes and portable
paths. No import is automatically replayed.

The unused legacy tables `arbk`, `atk2`, `BizList1` and old stored procedures are
excluded. They are not referenced by the application and some old procedure
definitions refer to obsolete columns. This is an application migration, not a
full archival backup of every historical database object. SQL Server logins,
server permissions, jobs and linked servers are not transferred.

The schema/data snapshot reflects the installed migrations and the actual legacy
master table definitions. Migration records are included, so `migrate` skips
changes already applied and runs new migrations normally. SQL Server 2016+ and
database compatibility level 130+ are required.

## Apache and the existing default site

After activating ARBK, enable its separate hostname with:

```bash
bash /cloudclusters/deploy-arbk.sh /cloudclusters/e-arbk-VERSION.zip apache
```

This command manages the ARBK block in CloudClusters' persistent
`/cloudclusters/config/apache/default.conf`, checks the PHP 8.1 FPM socket and
Apache syntax, then restarts Apache through Supervisor. It replaces the first
ARBK block with the packaged canonical block, removes additional ARBK blocks or
aliases, and preserves all non-ARBK virtual hosts and other file content. It keeps
a backup and restores the master file if syntax validation or restart fails.
`activate` restarts the `php-fpm` Supervisor service after switching releases to
clear OPcache. Existing virtual hosts and `/cloudclusters/default_site` are
preserved.

Add `arbk.kryeqyteti.net` to the same CloudClusters application, configure DNS and
its SSL certificate without changing the default domain. If TLS terminates at a
trusted proxy, confirm it preserves Host and sends `X-Forwarded-Proto=https`
before using `TRUST_PROXY_HEADERS=true`. If Apache terminates TLS, a separate
443 virtual host and certificate are also required; the supplied file is port 80.

Check `https://biznes.kryeqyteti.net/health.php`, login, users, listings and XLSX.
Also check the existing `https://e-aplikimet.kryeqyteti.net` site after reload.

Schedule (using the same account with environment read/shared-directory write access):

```cron
*/15 * * * * cd /cloudclusters/arbk/current && /usr/bin/php bin/run-scheduled.php >> /cloudclusters/arbk/shared/log/scheduled.log 2>&1
* * * * * cd /cloudclusters/arbk/current && /usr/bin/flock -n /cloudclusters/arbk/shared/annual-invoices.lock /usr/bin/php bin/process-annual-invoices.php 200 >> /cloudclusters/arbk/shared/log/annual-invoices.log 2>&1
```

The annual-invoice worker processes resumable batches. The web request only queues
the job, so closing the browser does not interrupt generation. To drain the queue
immediately without waiting for cron, run `php bin/process-annual-invoices.php 200`.

Do not start the scheduler until the initial snapshot verification is complete.
Configure backups in CloudClusters separately; deployment is not a backup policy.

## Subsequent code updates and recovery

For a later code-only release use `install`, `migrate`, then `activate`; do not
import a new local snapshot over an established production database. Shared files
and external settings survive releases. Old releases remain available. Switching
code to an older release does not reverse schema migrations; review compatibility
before doing so. Keep the previous release and a database backup before upgrades.

## Rebuilding on Windows

```powershell
php bin/database-transfer.php export dist/database-snapshot-NEW
powershell -ExecutionPolicy Bypass -File deploy/build-package.ps1 -Version VERSION -Snapshot dist/database-snapshot-NEW
```

For a code-only release when production already has the database, use:

```powershell
powershell -ExecutionPolicy Bypass -File deploy/build-code-package.ps1 -Version VERSION
```

On Linux or macOS (same package format; needs PHP, Composer, Python 3 and `sha256sum`):

```bash
bash deploy/build-code-package.sh VERSION      # e.g. 2026.10.22
```

On the server, after uploading the ZIP, its `.sha256`, `deploy-arbk.sh` and `deploy-simple.sh` to `/cloudclusters/`:

```bash
bash /cloudclusters/deploy-simple.sh VERSION    # checksum, install, migrate, preflight, activate, cron
```

To deploy straight from GitHub instead of uploading a ZIP, see [deploy-from-github.md](deploy-from-github.md).

This creates `dist/e-arbk-code-VERSION.zip` without a database snapshot or import
workbooks. The application migration SQL files are retained so `migrate` can apply
schema changes to the existing production database. Upload the ZIP, its `.sha256`
file and `dist/deploy-arbk.sh`; then run the `deploy` command to install the code,
apply pending migrations and activate the release. The deployment environment file
remains external at `/cloudclusters/arbk-env/.env`.

The exporter briefly holds shared locks over the selected application tables to
produce a consistent snapshot without changing source data/schema. It refuses
queued/processing imports and missing/changed workbook files. Snapshot directories
and version identifiers must be new. The builder includes current workspace code,
including reviewed uncommitted changes, excludes real environment files and dev
dependencies, replaces workstation DB defaults in the packaged copy, and emits
POSIX-path ZIP entries, per-file checksums and an archive checksum.
