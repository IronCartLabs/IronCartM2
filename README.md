# IronCartM2: Magento 2 security scanner

[![Latest version on Packagist](https://img.shields.io/packagist/v/ironcartlabs/magento-scan)](https://packagist.org/packages/ironcartlabs/magento-scan)
[![CI status](https://github.com/IronCartLabs/IronCartM2/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/IronCartLabs/IronCartM2/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/packagist/l/ironcartlabs/magento-scan)](LICENSE)
[![PHP 8.1, 8.2, 8.3, 8.4, 8.5](https://img.shields.io/badge/PHP-8.1%20%7C%208.2%20%7C%208.3%20%7C%208.4%20%7C%208.5-777BB4)](https://packagist.org/packages/ironcartlabs/magento-scan)

Read-only security checks for Magento 2 (Adobe Commerce and Magento Open Source), by [Ironcart][ironcart]. The module runs from `bin/magento` inside your store, so it can check things an external scanner cannot see: `composer.lock` advisories, admin 2FA coverage and stale admin accounts, `MAGE_MODE`, `app/etc/env.php` permissions, and risky PHP patterns in `app/code/`. 51 checks are registered, and 50 of them run with no account or licence. The result is a JSON report with severities and remediation links. The module is MIT-licensed and sends nothing to ironcart.dev unless you opt in.

## Install

```bash
composer require ironcartlabs/magento-scan
bin/magento module:enable IronCart_Scan
bin/magento setup:upgrade
```

Requires Magento 2.4.4 or later and PHP 8.1 / 8.2 / 8.3 / 8.4 / 8.5. Works on Adobe Commerce and Magento Open Source.

## Run

```bash
bin/magento ironcart:scan --format=json --output=./ironcart-scan.json
```

### Sample output

The report has five top-level keys: `schema_version`, `generated_at`, `magento` (version and edition), `summary` (finding counts by severity) and `findings`. Each finding has an `id`, `title`, `severity`, `evidence` and `remediation_url`.

This `summary` is real output from the CI sandbox: a freshly installed Magento Open Source 2.4.8-p2 on PHP 8.4, with the module installed by `composer require` ([CI run 43804470324](https://github.com/IronCartLabs/IronCartM2/actions/runs/43804470324), commit `b7bd65d`). CI logs the summary only, so no individual findings are reproduced here.

```json
{"critical": 9, "high": 6, "medium": 2, "low": 3, "info": 1}
```

**Docs and landing page:** [ironcart.dev/magento-security-scanner][landing]. Per-check reference: [ironcart.dev/docs/checks][checks].

## What it does

Runs a battery of whitebox checks against a live Magento 2 install (checks that no external scanner can perform) and emits a structured JSON report with severities and remediation links.

Representative checks:

- Magento version and outstanding security patches
- `MAGE_MODE` posture (developer mode in production = critical)
- Admin URL frontname (default `/admin` = high)
- Admin user inventory: count, last-login age, 2FA coverage
- `app/etc/env.php` permissions and crypt key presence
- Composer advisories against `composer.lock`
- Secure cookie and HTTPS configuration
- Indexer and cron health
- Core file and Composer package integrity against reference manifests. **Not active yet:** no reference manifests ship with the module, so every scan reports IC-071 and IC-073 ("not checked") instead of running these two checks
- Code-smell pattern scan over `app/code/` (`eval`, dynamic `include`, `preg_replace /e`, etc.)
- Content-Security-Policy posture probe against the storefront base URL
- Webhook subscription hygiene (plaintext HTTP, missing signing secret, private-network destinations)

51 checks are registered in `etc/di.xml`, and all of the code is MIT-licensed. 50 of them run with no account or licence. The 51st, the Recon file-integrity baseline diff (`Check/Integrity/FileHashCheck.php`, which reuses the IC-073 ID and adds IC-074), returns no findings without a verified Recon licence.

### Check IDs

The check inventory, in stable ID order. Each ID links to its reference page on ironcart.dev where one is published:

| ID | Severity (default) | Pack | Summary |
|----|--------------------|------|---------|
| [IC-001] | high     | PatchLevel  | Magento version vs latest security patch |
| [IC-002] | high     | PatchLevel  | Composer advisories against `composer.lock` |
| [IC-003] | critical | PatchLevel  | Adobe hotfix VULN-39341 for CVE-2026-75650 (APSB26-146, exploited in the wild) not applied, detected by file signature; info when the file layout is unrecognised |
| [IC-004] | critical | PatchLevel  | Adobe July 2026 isolated patch for CVE-2026-48356 (APSB26-73, exploited in the wild) not applied, detected by file signature; info when the patch status cannot be determined, or when the patch is applied but the REST cart-item upload code change is not present |
| [IC-005] | critical | PatchLevel  | Adobe August 2026 isolated patch for CVE-2026-71362 (APSB26-92, exploited in the wild) not applied, detected by file signature; info when the patch status cannot be determined. Adobe does not say which change in the patch fixes this CVE; the check reads the patch's only change to customer account code |
| [IC-010] | high     | Admin       | Admin URL frontname is default `/admin` |
| [IC-011] | medium   | Admin       | Stale active admin accounts (no login > 90d) |
| [IC-012] | high     | Admin       | 2FA coverage across admin users |
| [IC-013] | medium   | Admin       | Weak-password indicators on admin accounts |
| IC-014 | high / medium / info | AdminAudit | Admin activity in the last 24 hours: new admin users (high), modified admin user rows and password resets (medium), a login IP-prefix summary (info), and logins outside the configured business hours (high). Finding IDs carry a suffix, for example `IC-014.new-admin` |
| [IC-020] | critical | Runtime     | `MAGE_MODE` is `developer` in production |
| [IC-021] | high     | Runtime     | Cookies not flagged secure / httpOnly |
| [IC-022] | high     | Runtime     | HTTPS not enforced on storefront/admin |
| [IC-023] | medium   | Runtime     | CSP mode (report-only vs. enforced) |
| [IC-024] | medium   | Runtime     | Profiler enabled in production |
| [IC-030] | high     | Filesystem  | `app/etc/env.php` is world-readable |
| [IC-031] | medium   | Filesystem  | `app/etc/env.php` ownership mismatch |
| [IC-032] | high     | Filesystem  | Crypt key missing or default-shaped |
| [IC-033] | medium   | Filesystem  | Unexpectedly writable directories |
| [IC-034] | low      | Filesystem  | Stray dev-tooling files in document root |
| [IC-040] | medium   | Operational | Indexer is in invalid / reindex-required state |
| [IC-041] | medium   | Operational | Cron last-run age exceeds threshold |
| [IC-042] | medium   | Operational | Cron error rate over the recent window |
| [IC-043] | medium   | Operational | Message-queue backlog over depth threshold |
| [IC-050] | critical | CodeSmell   | `eval()` invocation in `app/code/**` |
| [IC-051] | critical | CodeSmell   | `unserialize($_REQUEST/$_GET/$_POST/$_COOKIE)`, RCE vector |
| [IC-052] | high     | CodeSmell   | Dynamic `include`/`require` (variable path), LFI / RFI vector |
| [IC-053] | high     | CodeSmell   | Shell execution from PHP (`shell_exec`, `exec`, backticks, ...) |
| [IC-054] | critical | CodeSmell   | `preg_replace` with `/e` modifier, RCE vector |
| [IC-060] | varies   | Cve         | Composer package CVE cross-reference via `ironcart.dev/api/cve` proxy (opt-in, default OFF; severity from advisory CVSS v3 score) |
| [IC-061] | low / info | Cve       | OSV cross-reference unavailable (the IC-060 lookup failed) or incomplete (some packages were not checked). Info when the only packages not checked are installed from a branch |
| [IC-070] | high     | FileIntegrity | Core file SHA-256 differs from the reference manifest. Cannot fire yet: no reference manifest ships with the module |
| [IC-071] | low      | FileIntegrity | Core file integrity was not checked: no reference manifest for this Magento version and edition. Reported on every scan until manifests ship; a coverage gap, not a pass |
| [IC-072] | high     | FileIntegrity | `composer.lock` package `dist.shasum` differs from the reference manifest. Cannot fire yet: no reference manifest ships with the module |
| [IC-073] | low      | FileIntegrity | Composer package integrity was not checked: no reference manifest for this Magento version and edition. Reported on every scan until manifests ship; a coverage gap, not a pass |
| IC-074 | low      | Integrity   | Recon file-integrity baseline not yet generated. Emitted only with a Recon licence, until `bin/magento recon:integrity:rebaseline` has been run |
| [IC-080] | high     | Runtime/Csp | Storefront response has no `Content-Security-Policy` header |
| [IC-081] | medium   | Runtime/Csp | CSP has no `report-uri` / `report-to` directive |
| [IC-082] | high     | Runtime/Csp | `script-src` (or `default-src` fallback) allows `'unsafe-inline'` / `'unsafe-eval'` |
| [IC-083] | medium   | Runtime/Csp | `frame-ancestors` missing or set to `*` |
| [IC-084] | high     | Runtime/Csp | Storefront CSP is `report-only` while `MAGE_MODE=production` |
| [IC-085] | low      | Runtime/Csp | Storefront base URL appears unconfigured (default `example.com`) |
| [IC-090] | high     | Webhooks    | Webhook destination over plaintext HTTP |
| [IC-091] | high     | Webhooks    | Webhook signature secret missing |
| [IC-092] | medium   | Webhooks    | Webhook retry policy unsafe (too many / too short) |
| [IC-093] | medium   | Webhooks    | Webhook destination resolves to a private network |
| [IC-910] | medium   | Hyva        | Hyvä Tailwind / postcss config file reachable under `pub/static/` |
| [IC-911] | medium / low | Hyva    | Hyvä Checkout CSP whitelist contains hashes not present in the installed checkout version (medium); manifest unavailable for installed version (low) |
| [IC-912] | high / medium | Hyva   | `hyva-themes/*` composer package installed below the bundled min-version floor (high when the floor is security-tagged, medium otherwise) |
| [IC-913] | medium   | Hyva        | Hyvä theme template references Alpine.js from a public JS CDN (jsdelivr / unpkg / cdnjs / esm.sh / jspm / skypack) instead of a vendored asset |
| [IC-921] | medium   | PwaStudio   | GraphQL introspection enabled (`graphql/validation/disable_introspection = 0`) while `MAGE_MODE=production` |
| [IC-922] | medium   | PwaStudio   | GraphQL `queryDepth` / `queryComplexity` DI arguments raised above Magento's own defaults (depth > 20; complexity > 300 up to 2.4.7, > 1000 from 2.4.8), or depth limit disabled |
| [IC-923] | high     | PwaStudio   | GraphQL `web/graphql/cors_allowed_origins` contains a wildcard (`*`, `null`, or `*.example.com`) |
| IC-200 | high     | Integrity   | `app/etc/env.php` file mode is not `0640` or stricter |
| IC-201 | high     | Integrity   | `app/etc/env.php` owner is `root` or a known webserver user |
| IC-202 | high     | Integrity   | `app/etc/env.php` is a symlink |
| IC-203 | high     | Integrity   | `crypt.key` matches a documented default value |
| IC-204 | high     | Integrity   | A `db.connection.*` entry has an empty password |
| IC-205 | high     | Integrity   | `session.save = 'files'` with no explicit `save_path` |

The **Hyva** pack (IC-910..IC-913) only emits findings when the storefront is detected as Hyvä — either the `Hyva_Theme` module is registered with Magento, or `hyva-themes/*` packages are present in `composer.lock`. Non-Hyvä stores see zero findings from this pack. Detection is read-only and runs only when Magento itself is detected.

The **PwaStudio** pack (IC-921..IC-923) only emits findings when PWA Studio is detected — either a `magento/pwa` / `magento/module-pwa` composer package is installed, or the Magento-root `package.json` references `@magento/pwa-studio` / `@magento/venia-ui` / `@magento/peregrine` / `@magento/venia-concept`, or a `pwa-studio.config.json` / `venia.config.json` / `packages/venia-concept/` marker exists at the Magento root. Detection is read-only.

The **CodeSmell** pack scans `<magento_root>/app/code/**/*.php` only. Composer-managed code under `vendor/` is covered by IC-001/IC-002; core code is the job of the file-integrity pack (IC-070..IC-073), which does not run yet because no reference manifests ship (see the IC-071 / IC-073 rows above), so core code is currently not covered by any check.

Remediation links follow the pattern `https://ironcart.dev/docs/checks/<ID>`.

### Network access posture

Every check is **read-only by default**. The module's outbound surface is intentionally small and entirely opt-in:

1. **IC-080..IC-085 CSP posture pack**: issues **one HEAD request to the merchant's own storefront base URL** per scan. Gated by `LoopbackHostGuard` (loopback `localhost` / `127.0.0.1` / `*.localhost` / `::1`, RFC1918 / RFC3927 / RFC4193 private addresses, or exactly the hostname Magento has configured as its base URL; anything else is rejected before any socket is opened). UA `IronCart-Scan/<module-version> (security-posture-check)`, 5s timeout, zero redirects. No outbound calls leave the merchant's infrastructure.
2. **IC-060 CVE cross-reference**: **opt-in, default OFF.** When the operator enables `ironcart_scan/cve/enabled` in Stores > Configuration > Ironcart > Scan, the check POSTs the installed Composer package list (name + version only; no PII, no domain, no admin username, no IP) to `https://ironcart.dev/api/cve` for OSV.dev cross-referencing. The hardened cURL client asserts the URL host equals `ironcart.dev` *before* opening a socket; it follows zero redirects, constrains protocols to HTTP / HTTPS, sends no cookies, applies a 10s connect / 30s total timeout, and sends UA `IronCart-Scan/<module-version> (cve-cross-reference)`. Transport failure, an error status or an unreadable answer emits one `IC-061` LOW finding and continues the scan. Payloads with > 500 packages are batched into 200-package chunks. Advisories are listed by release version, so a package installed from a branch, such as `dev-main` or `2.4.x-dev`, is left out of the lookup and named in an `IC-061` finding in the local report. That finding is only `info` when nothing else is missing, because Magento 2.4.8 and later have such packages in their own `composer.lock`. Releases v1.3.0 to v1.6.3 discarded every answer, so with the lookup on they always reported `IC-061` and never an advisory ([#273](https://github.com/IronCartLabs/IronCartM2/issues/273)).
3. **`bin/magento ironcart:scan --upload`** (optional): one HTTPS POST to `https://ironcart.dev/api/scan/ingest` after a scan, gated by `ironcart_scan/upload/enabled` (default `0`). Host-pinned to `ironcart.dev`, full TLS verification, `FOLLOWLOCATION=0`, HTTPS-only protocol set. Payload contains findings with their evidence, the composer package list, Magento version + edition, the module version, the store base URL and, if one is configured, the Pro license blob; **never** the admin email, admin usernames or anything derived from them, or any customer / order PII. See [docs/UPLOAD.md](docs/UPLOAD.md).
4. **Continuous monitoring cron** (optional): Magento cron job `ironcart_scan_upload_cron` runs `bin/magento ironcart:scan --upload` on the operator-configured schedule (default daily at 03:00 store time). Gated by `ironcart_scan/cron/enabled` (default `0`) AND requires the `--upload` flow above to be enabled. **Outbound only**: the merchant store never accepts inbound connections from ironcart.dev. The merchant controls when scans run by editing the schedule in admin. See [Continuous monitoring](#continuous-monitoring-optional) below.
5. **Recon sender** (optional): with a Recon connection key configured, two signed HTTPS POSTs to `https://ironcart.dev/api/magento-recon/events`, once a day from cron or on demand with `bin/magento ironcart:recon:push`. There is no key by default, and without one nothing is collected or sent. Sends the Composer package list (names and versions), Magento version + edition, the module version and the https base URLs of the store's websites; no admin, customer or order data. `--dry-run` prints the exact payload. Connection keys are not available on ironcart.dev yet. See [docs/RECON.md](docs/RECON.md).

## Upload to ironcart.dev (optional)

The `--upload` flag POSTs the scan results to [ironcart.dev][ironcart] for a hosted, shareable report. **Uploading needs a [Recon][recon] subscription.** Without an upload token, a scan only writes the local report. **Off by default.** To enable it:

1. Get an upload token. Ironcart issues tokens to Recon subscribers on request: ask through the [contact page][contact].
2. In Magento admin: **Stores > Configuration > Ironcart > Scan > Scan Upload**.
3. Set **Enable scan upload to ironcart.dev** = Yes.
4. Paste your token into **ironcart.dev upload token**.
5. Save.

Then:

```bash
bin/magento ironcart:scan --upload --format=json
```

The command prints `Scan uploaded: <view_url>` after a successful upload. Releases v1.3.0 to v1.6.3 print `Scan uploaded (server returned no view_url).` instead; the server did accept the upload ([#273](https://github.com/IronCartLabs/IronCartM2/issues/273)).

**What gets sent:** every finding (check ID, severity, title, remediation URL and the finding's evidence), the composer package list (names and versions), Magento version + edition, the module version, the store base URL and, if one is configured and valid, your Pro license blob. Evidence is what the check recorded, so it can include file paths, config values and admin user IDs (IC-012). The admin audit (IC-014) is sent as counts and flags only.<br/>
**What is NEVER sent:** admin usernames or any value derived from them (hashes included), admin login IP addresses or prefixes, your Magento admin email, customer / order PII, secrets from `app/etc/env.php`, or any session cookies. `--include-usernames` only adds usernames to the local report; the upload always leaves them out, and there is no option that sends them.

A Recon subscription also covers continuous monitoring, multi-channel notifications, and additional server-side external scan checks.

Full wire contract, payload shape, and operator-troubleshooting matrix: [docs/UPLOAD.md](docs/UPLOAD.md).

### Multi-store / agency: env vars + CLI overrides

Agencies running one Composer install per client can skip the admin UI paste flow. The license blob and upload token resolve in this order, highest precedence first:

1. **CLI override** — `bin/magento ironcart:scan --upload --license=<blob> --upload-token=<token>`. One-shot; never persisted to `core_config_data`.
2. **Env var** — `IRONCART_SCAN_LICENSE_BLOB`, `IRONCART_SCAN_UPLOAD_TOKEN`, `IRONCART_SCAN_UPLOAD_ENABLED`. Read at scan time; useful on Magento Cloud, Docker, Kubernetes, CI.
3. **Admin config** — the existing **Stores > Configuration > Ironcart > Scan** paste flow. Per-website / per-store scope wins over default scope via Magento's standard scope resolution.

Verification posture is identical at every layer — the same Ed25519 `LicenseVerifier` runs on the resolved value. See [docs/UPLOAD.md#multi-store-agency-configuration-env-vars--cli-overrides](docs/UPLOAD.md#multi-store-agency-configuration-env-vars--cli-overrides) for the full resolution table and examples.

## Continuous monitoring (optional)

The module ships a Magento cron job that runs `bin/magento ironcart:scan --upload` on a schedule you control, so [ironcart.dev][ironcart] always has a fresh view of your store's posture without you remembering to run the CLI by hand.

> **Outbound only.** Your store does **not** accept any inbound connections from ironcart.dev. The cron is a pull-from-store-and-push-outbound loop: the merchant store decides when to run, and ironcart.dev is purely a receiver. This preserves the read-only, opt-in-network posture of the module.

**Off by default.** Enable in admin:

1. Configure the upload flow first (see above; it needs a Recon subscription): paste your token, set **Enable scan upload to ironcart.dev** = Yes. The cron reuses the same token; no separate credential surface.
2. In Magento admin: **Stores > Configuration > Ironcart > Scan > Continuous Monitoring**.
3. Set **Enable scheduled scan + upload** = Yes.
4. Optionally edit **Schedule (crontab expression)**. Defaults to `0 3 * * *` (daily at 03:00 store-server time). Standard crontab syntax, re-read on every cron tick (no `cron:install` reboot needed).
5. Save and flush config (`bin/magento cache:flush config`).

The job runs in the `ironcart_scan` cron group, declared in `etc/cron_groups.xml`. Releases v1.2.0 to v1.6.3 shipped without that file, so Magento never scheduled the job and the scheduled scan did not run on those versions ([#243](https://github.com/IronCartLabs/IronCartM2/issues/243)).

`bin/magento cron:run --group=ironcart_scan` only runs jobs whose scheduled time has arrived, so it is not a manual trigger. To test the upload now, run `bin/magento ironcart:scan --upload`. To confirm the job is being scheduled, look for `ironcart_scan_upload_cron` rows in the `cron_schedule` table shortly before the scheduled time (Magento schedules 20 minutes ahead).

**Using both command-line and scheduled uploads can give two store entries.** ironcart.dev identifies a store by its base URL. A command-line upload with `MAGE_RUN_CODE` set to another store sends that store's URL, while a scheduled upload always sends the default store view's URL. If the two URLs differ, ironcart.dev lists the install as two stores. To keep one entry, run the command-line upload without `MAGE_RUN_CODE`.

Each run logs a single outcome line to `var/log/ironcart_scan.log`:

```
[2026-05-17T03:00:01+00:00] ironcart_scan_cron.INFO: IronCart_Scan: cron upload run starting (continuous monitoring).
[2026-05-17T03:00:04+00:00] ironcart_scan_cron.INFO: IronCart_Scan: cron upload succeeded {"view_url":"https://ironcart.dev/scan/abc123"}
```

If ironcart.dev refuses an upload because the upload limit is reached, the cron logs an "upgrade required" line with the `upgrade_url` returned by the server, exits non-zero, and the `cron_schedule` row goes red so your standard cron-monitoring tooling picks it up:

```
[2026-05-17T03:00:04+00:00] ironcart_scan_cron.WARNING: IronCart_Scan: cron upload blocked (upgrade required) {"upgrade_url":"https://ironcart.dev/pricing?from=cron-402","category":"quota_exceeded"}
```

If the cron is enabled but **Enable scan upload to ironcart.dev** is No, the scan runs, nothing is sent, and the log says so instead of reporting success:

```
[2026-05-17T03:00:04+00:00] ironcart_scan_cron.WARNING: IronCart_Scan: cron scan ran but the upload was skipped — Scan Upload is disabled (ironcart_scan/upload/enabled or IRONCART_SCAN_UPLOAD_ENABLED). Nothing was sent to ironcart.dev and the result was not stored. Enable Scan Upload, or turn Continuous Monitoring off.
```

Full documentation: [ironcart.dev/docs/scanner/continuous-monitoring][continuous-monitoring].

## Running scans asynchronously

The admin **Run Scan Now** button (System > Tools > Security Scans > Run Scan Now) enqueues a scan via Magento's DB message queue rather than running it inline. The queued row is created up-front so the admin grid shows it immediately, then a **queue consumer** picks it up and runs the actual checks. (The continuous-monitoring cron does not use the queue: it runs the scan inline and uploads it, and writes no row to the admin grid.)

As long as Magento's own cron is running (`bin/magento cron:install`, the standard Magento prerequisite), queued scans drain automatically — the module ships its own cron job (`ironcart_scan_consumer_drain`, in `etc/crontab.xml`) that drives `ironcartScanRunConsumer` every minute. **No `app/etc/env.php` changes required.**

A fresh **Run Scan Now** click flips from `QUEUED` to a terminal status within one or two cron ticks. The drain runs at most one scan per tick, so a backlog drains at about one scan per minute. With nothing queued it does one database lookup and exits. It has no time limit of its own: a running scan is never cut off, and if one takes longer than a minute the next tick is skipped rather than run alongside it.

### Already running a dedicated consumer supervisor?

If your hosting setup already runs `bin/magento queue:consumers:start ironcartScanRunConsumer` under a long-lived supervisor (systemd unit, supervisord, pm2, etc.), that keeps working. The module's cron tick skips while the supervisor is running a scan, and each queued scan is handed to one consumer only, so the queue is never double-drained. Without `--max-messages`, as below, the supervisor waits for scans indefinitely. With `--max-messages` it also exits after about a second on an empty queue, so your process manager must restart it. Example systemd unit:

```ini
[Service]
ExecStart=/var/www/magento/bin/magento queue:consumers:start ironcartScanRunConsumer
Restart=always
User=www-data
WorkingDirectory=/var/www/magento
```

The legacy `cron_consumers_runner` edit in `app/etc/env.php` is no longer necessary for this module. On installs where the `consumers_runner` cron group IS active (Magento's default), the consumer's per-message handler takes the `ironcart_scan_consumer_drain` named lock so the module's drain cron and core's consumer-runner can coexist without double-processing a queued scan — only one process executes `checkRegistry->runAll()` at a time across all drivers. If two scans overlap, the second waits for the first; after a minute of waiting it goes back on the queue and is picked up again. See [IronCartM2#155](https://github.com/IronCartLabs/IronCartM2/issues/155) for the race-close details.

### Detection: the stuck-QUEUED admin notice

On installs where Magento's own cron is not running at all (so neither the module's drain job nor any supervisor is driving the queue), every **Run Scan Now** click leaves a row permanently at status `QUEUED` with an empty `Finished` column and all-zero severity totals. To stop that bug from being silent, the module fires an admin notice (severity MAJOR, visible in the admin notice bell) whenever it sees any `ironcart_scan_run` row whose status is `queued` and whose `started_at` is older than 60 seconds. The threshold is operator-tunable via `ironcart_scan/runtime/consumer_alert_threshold_seconds` (lower it to fire faster on a sluggish consumer; raise it if you have a chronically slow cron tick).

The notice clears automatically the next time the queued rows drain to a terminal status.

## Compatibility

- **CI-tested:** Magento 2.4.7 (on PHP 8.2 and 8.3), Magento 2.4.8 (on PHP 8.4), and Magento 2.4.9 (on PHP 8.4 and 8.5, added in [#196](https://github.com/IronCartLabs/IronCartM2/issues/196)). A dedicated PHP 8.5 surface-validation job (`php -l` + phpcs Magento2) also runs on every PR
- **Community-supported only (no CI):** Magento 2.4.4, 2.4.5, 2.4.6 — Adobe's [lifecycle policy](https://experienceleague.adobe.com/en/docs/commerce-operations/release/planning/lifecycle-policy) marks these end-of-life, and their composer metapackages now carry an unresolvable `sebastian/comparator` constraint conflict with current PHPUnit 9.6 patch releases (see [#178](https://github.com/IronCartLabs/IronCartM2/issues/178)). The module's runtime code still targets Magento 2.4.4+ — installs may still work on legacy versions, but we no longer gate releases on them
- PHP 8.1, 8.2, 8.3, 8.4, 8.5
- Adobe Commerce and Magento Open Source

### Magento / PHP support matrix

| Magento  | PHP 8.1 | PHP 8.2 | PHP 8.3 | PHP 8.4 | PHP 8.5 |
|----------|---------|---------|---------|---------|---------|
| 2.4.7    | yes     | CI      | CI      | n/a     | n/a     |
| 2.4.8    | n/a     | yes     | yes     | CI      | n/a     |
| 2.4.9    | n/a     | n/a     | yes     | CI      | CI      |

Legend: **CI** = exercised in `.github/workflows/ci.yml` on every PR; **yes** = `composer install` resolves cleanly per the widened `composer.json` constraints; **n/a** = combination not supported by Adobe for the given Magento minor.

Magento 2.4.9 dropped PHP 8.1 / 8.2 (its platform constraint is `~8.3.0||~8.4.0||~8.5.0`, verified against the [`2.4.9` tag](https://github.com/magento/magento2/blob/2.4.9/composer.json)); the module keeps its PHP 8.1 / 8.2 arms for the older Magento lines.

## Translations

Bundled locales:

- `en_US`: source
- `de_DE`, `fr_FR`, `es_ES`, `nl_NL`: **machine-translated stubs**

Set `MAGE_DEFAULT_LOCALE=de_DE` (or change **Stores > Configuration > General > Locale Options**) and the CLI help text plus the admin findings grid render in the active locale. The JSON report (`bin/magento ironcart:scan --format=json`) is locale-independent: finding `title` / `severity` are stable English so downstream consumers can grep them.

Native-speaker refinements are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md#translations).

## Local development

Run `make sandbox` for a one-command Magento 2 install with this module symlinked in (wraps [markshust/docker-magento](https://github.com/markshust/docker-magento)). See [docs/sandbox.md](docs/sandbox.md) for prerequisites, Adobe auth keys, the M2/PHP matrix, and known papercuts.

## Testing

Three layers of automated coverage run in CI on every PR (`.github/workflows/ci.yml`):

- **Unit tests** — `Test/Unit/**` via PHPUnit on PHP 8.1 / 8.2 / 8.3. No Magento source needed; the CI cell strips `magento/framework` from `composer.json` before installing so the Magento-free `Test/Unit/Report/**` slice runs cleanly. Magento-typed test subtrees (`Test/Unit/Check/**`) are validated end-to-end by the integration cells below.
- **Lint** — `magento/magento-coding-standard` ^32 (phpcs) + phpstan level 6 against the pure-PHP report builder slice.
- **Integration sandbox cells** — docker-compose Magento sandbox (MariaDB + OpenSearch + Redis + `markoshust/magento-php` pinned to a sha256 digest) booted by three cells:
  - `integration` — default **Luma** storefront; runs `bin/magento ironcart:scan --format=json` and asserts the v0 report shape (`schema_version`, `findings`, `summary`) plus the IC-072 composer-lock baseline.
  - `integration-hyva` — adds `hyva-themes/magento2-theme-module` and plants an IC-913 CDN-Alpine fixture template under `app/design/frontend/`, then runs `tests/sandbox/hyva-integration.php` to assert IC-910..IC-913 and the CheckRegistry wiring.
  - `integration-pwa` — plants PWA Studio detection fixtures (`package.json` + `pwa-studio.config.json` markers; no npm install) and pre-configures the GraphQL admin knobs IC-921 / IC-922 / IC-923 read, then runs `tests/sandbox/pwa-integration.php` to assert the PWA pack fires end-to-end.

  All three integration cells are gated on the `INTEGRATION_ENABLED` repo variable (Magento composer auth wiring lives in repo secrets — see [#18](https://github.com/IronCartLabs/IronCartM2/issues/18)). Pinned to Magento 2.4.7-p5 / PHP 8.3 on PR runs; the full Magento 2.4.7 × PHP 8.2/8.3 matrix runs on pushes to `main` or PRs labelled `v0`. Legacy 2.4.4–2.4.6 cells were dropped in [#178](https://github.com/IronCartLabs/IronCartM2/issues/178) — see the Compatibility section above for why.

## Security

This module is read-only. Its outbound network surface is documented in [Network access posture](#network-access-posture) above and is opt-in by default:

- The IC-080..IC-085 CSP HEAD probe is gated by a loopback / RFC1918 / configured-base-URL allow-list.
- The IC-060 CVE cross-reference POST is gated by an `ironcart.dev` host allowlist (default OFF).
- The `--upload` flag for hosted reporting at ironcart.dev is off by default (see [docs/UPLOAD.md](docs/UPLOAD.md)).
- The Magento cron job that drives the `--upload` flow on the operator's schedule is off by default (see [Continuous monitoring](#continuous-monitoring-optional)). Outbound only: the merchant store accepts no inbound connections from ironcart.dev.
- The Recon sender does nothing until a connection key is configured (see [docs/RECON.md](docs/RECON.md)).

See [SECURITY.md](SECURITY.md) for the vulnerability disclosure policy.

## License

MIT, see [LICENSE](LICENSE).

[ironcart]: https://ironcart.dev/?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[landing]: https://ironcart.dev/magento-security-scanner?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[checks]: https://ironcart.dev/docs/checks?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[recon]: https://ironcart.dev/recon?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[contact]: https://ironcart.dev/contact?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[continuous-monitoring]: https://ironcart.dev/docs/scanner/continuous-monitoring?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-001]: https://ironcart.dev/docs/checks/IC-001?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-002]: https://ironcart.dev/docs/checks/IC-002?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-003]: https://ironcart.dev/docs/checks/IC-003?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-004]: https://ironcart.dev/docs/checks/IC-004?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-005]: https://ironcart.dev/docs/checks/IC-005?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-010]: https://ironcart.dev/docs/checks/IC-010?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-011]: https://ironcart.dev/docs/checks/IC-011?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-012]: https://ironcart.dev/docs/checks/IC-012?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-013]: https://ironcart.dev/docs/checks/IC-013?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-020]: https://ironcart.dev/docs/checks/IC-020?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-021]: https://ironcart.dev/docs/checks/IC-021?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-022]: https://ironcart.dev/docs/checks/IC-022?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-023]: https://ironcart.dev/docs/checks/IC-023?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-024]: https://ironcart.dev/docs/checks/IC-024?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-030]: https://ironcart.dev/docs/checks/IC-030?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-031]: https://ironcart.dev/docs/checks/IC-031?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-032]: https://ironcart.dev/docs/checks/IC-032?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-033]: https://ironcart.dev/docs/checks/IC-033?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-034]: https://ironcart.dev/docs/checks/IC-034?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-040]: https://ironcart.dev/docs/checks/IC-040?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-041]: https://ironcart.dev/docs/checks/IC-041?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-042]: https://ironcart.dev/docs/checks/IC-042?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-043]: https://ironcart.dev/docs/checks/IC-043?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-050]: https://ironcart.dev/docs/checks/IC-050?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-051]: https://ironcart.dev/docs/checks/IC-051?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-052]: https://ironcart.dev/docs/checks/IC-052?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-053]: https://ironcart.dev/docs/checks/IC-053?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-054]: https://ironcart.dev/docs/checks/IC-054?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-060]: https://ironcart.dev/docs/checks/IC-060?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-061]: https://ironcart.dev/docs/checks/IC-061?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-070]: https://ironcart.dev/docs/checks/IC-070?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-071]: https://ironcart.dev/docs/checks/IC-071?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-072]: https://ironcart.dev/docs/checks/IC-072?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-073]: https://ironcart.dev/docs/checks/IC-073?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-080]: https://ironcart.dev/docs/checks/IC-080?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-081]: https://ironcart.dev/docs/checks/IC-081?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-082]: https://ironcart.dev/docs/checks/IC-082?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-083]: https://ironcart.dev/docs/checks/IC-083?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-084]: https://ironcart.dev/docs/checks/IC-084?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-085]: https://ironcart.dev/docs/checks/IC-085?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-090]: https://ironcart.dev/docs/checks/IC-090?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-091]: https://ironcart.dev/docs/checks/IC-091?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-092]: https://ironcart.dev/docs/checks/IC-092?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-093]: https://ironcart.dev/docs/checks/IC-093?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-910]: https://ironcart.dev/docs/checks/IC-910?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-911]: https://ironcart.dev/docs/checks/IC-911?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-912]: https://ironcart.dev/docs/checks/IC-912?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-913]: https://ironcart.dev/docs/checks/IC-913?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-921]: https://ironcart.dev/docs/checks/IC-921?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-922]: https://ironcart.dev/docs/checks/IC-922?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
[IC-923]: https://ironcart.dev/docs/checks/IC-923?utm_source=github-readme&utm_medium=oss-funnel&utm_campaign=oss-module-install
