# Production on vps-grnk (CloudPanel, nginx)

Production address: **https://biznes.kryeqyteti.net** (since 2026-12-14).
The old address `https://arbk.kryeqyteti.net` is a permanent `301` to the same path on biznes and must stay:
permits issued earlier contain `https://arbk.kryeqyteti.net/verify-permit.php?token=…`.

The CloudClusters deployment (`/cloudclusters/arbk`, Apache) was retired at cut-over on 2026-11-22. The documents
[production-deployment.md](production-deployment.md), [deployment-bundle.md](deployment-bundle.md),
[deploy-from-github.md](deploy-from-github.md) and the Apache tooling in `deploy/` describe that server only.

## Layout

| Item | Value |
| --- | --- |
| CloudPanel site | `arbk.kryeqyteti.net` (internal name kept), site user `arbk`, PHP 8.1 FPM |
| Releases | `/home/arbk/htdocs/arbk.kryeqyteti.net/releases/<UTC stamp>` |
| Active release | `/home/arbk/htdocs/arbk.kryeqyteti.net/current` → release (symlink) |
| Document root | `current/public` |
| Settings | `/home/arbk/shared/arbk.kryeqyteti.net.env` (root:arbk 640), passed as `ARBK_ENV_FILE` |
| SSO settings | `/home/arbk/shared/arbk-sso.php` (root:arbk 640) |
| Storage | `/home/arbk/storage/var/{log,imports,documents}`; each release's `var/` is a symlink to it |
| Locks | `/home/arbk/storage/locks/*.lock` |

The database is a remote SQL Server; `APP_URL=https://biznes.kryeqyteti.net`.

## Deploying a release

1. `git archive <commit>` into a new `releases/<UTC stamp>` directory.
2. In the release: `composer install --no-dev --classmap-authoritative`.
3. Replace `var/` with a symlink to `/home/arbk/storage/var`; write a `RELEASE` file (commit, branch, stamp).
4. Permissions: owner `root:arbk`, directories 750 / files 640, `public/` 755 / 644.
5. Back up the database, then run `php bin/migrate.php` and `php bin/preflight-production.php` as user `arbk`
   with `ARBK_ENV_FILE` set.
6. Switch atomically: `ln -sfn releases/<stamp> current.new && mv -T current.new current`.
   nginx uses `$realpath_root`, so no PHP-FPM reload is needed.
7. Check `https://biznes.kryeqyteti.net/health.php`, login through the SSO, the dashboard and the business list.

## nginx (vhost file and CloudPanel template, kept identical)

- `server_name biznes.kryeqyteti.net arbk.kryeqyteti.net;` in both server blocks.
- 443 block: host `arbk.kryeqyteti.net` returns `301 https://biznes.kryeqyteti.net$request_uri`, except `/.well-known/`
  (certificate renewal).
- 8080 block: the rewrites from `public/.htaccess` (`/admin/dashboard`, `/admin/businesses`,
  `/admin/businesses/classification`, `/admin/businesses/<id>`), `fastcgi_param ARBK_ENV_FILE …`,
  `SCRIPT_FILENAME`/`DOCUMENT_ROOT` from `$realpath_root`.
- Certificate: Let's Encrypt for both names, issued with
  `clpctl lets-encrypt:install:certificate --domainName=arbk.kryeqyteti.net --subjectAlternativeName=biznes.kryeqyteti.net`.

## SSO

`SSO_MODE=only`; client `arbk` at `https://sso.kryeqyteti.net`. Registered on the SSO side:
redirect `https://biznes.kryeqyteti.net/auth/sso-callback.php`, post-logout `https://biznes.kryeqyteti.net/`,
back-channel `…/auth/sso-backchannel.php`, provisioning `…/auth/sso-provision.php` (all on biznes).
A change of address must be made on both sides (SSO client and `arbk-sso.php`).

## Scheduled jobs (`/etc/cron.d/e-arbk`, user `arbk`, `flock`)

| Schedule | Command | Log |
| --- | --- | --- |
| every minute | `bin/process-imports.php` | `storage/var/log/imports.log` |
| every minute | `bin/process-annual-invoices.php 200` | `storage/var/log/annual-invoices.log` |
| every 15 minutes | `bin/run-scheduled.php` | `storage/var/log/scheduled.log` |
| every minute | `bin/process-campaign.php` (sends only what an admin queued) | `storage/var/log/campaign.log` |
| every 10 minutes | `bin/process-campaign-bounces.php` (needs `CAMPAIGN_BOUNCE_MAILBOX` + Graph Mail.Read) | `storage/var/log/campaign-bounces.log` |

`BACKUP_MODE=managed`: no backup job. Logs are rotated weekly (12 kept, compressed) by
`/etc/cron.d/e-arbk-logrotate` as user `arbk` with `/home/arbk/shared/logrotate.conf`.

## Email campaigns (Admin → Fushata e urimit)

- One recipient per unique business e-mail; queued by an administrator per NACE sector; limits in the campaign
  settings (at most 4 000 a day, 15 a minute, 08:00–17:00, listed dates and/or weekdays from a date).
- Sender: `CAMPAIGN_SENDER_MAILBOX` (empty = `GRAPH_SENDER_MAILBOX`). The SSO also sends its codes from info@, so keep the
  daily total well under the Exchange limit (~10 000 recipients per mailbox per day).
- Link: `/urim.php?t=…` (60 days). Opening is only recorded; a person's action confirms the address (button,
  self-declaration, registration). Self-declarations are applied after review (Admin → Vetëdeklarimet).
- Bounces: `CAMPAIGN_BOUNCE_MAILBOX=info@kryeqyteti.net` and Graph Mail.Read limited to that mailbox. The reader walks every
  message since its watermark (`var/campaign-bounces.json`, which also feeds the admin page status) and opens only messages whose
  subject looks like a bounce. Each campaign e-mail carries `X-EARBK-Fushata: r<id>-<random>`.
