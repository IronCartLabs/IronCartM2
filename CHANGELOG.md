# Changelog

All notable changes to `ironcartlabs/magento-scan` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.7.0] - [PENDING: release date]

This release corrects many checks that read the wrong setting, adds checks for
CVE-2026-48356 and CVE-2026-71362, and makes Continuous Monitoring run on its
schedule for the first time. **Your report will look different after the upgrade.** Read the
notes below first.

### Before you upgrade

- **Continuous Monitoring starts working.** No earlier release ever ran the scheduled scan, although the setting could be switched on. If **Enable scheduled scan + upload** (in the **Continuous Monitoring** group) and **Scan Upload** are both on and an upload token is set, the store starts uploading its scan to ironcart.dev on the configured schedule (default 03:00 daily) after this upgrade. If you do not want that, set **Stores > Configuration > Ironcart > Scan > Continuous Monitoring > Enable scheduled scan + upload** to **No** before you upgrade. With that setting on:
  - If Scan Upload is off, the scan runs, nothing is sent, and a warning is logged.
  - If an upload is refused or fails, for example because the token has expired or an upload limit is reached, the job ends with status `error` in `cron_schedule`. This repeats on every run until the cause is fixed. The reason is in `var/log/ironcart_scan.log`.
  - If your own crontab already runs `ironcart:scan --upload`, the store uploads twice. Keep only one of the two.
- **New findings to expect:**
  - `IC-004` CRITICAL if Adobe's July 2026 patch for CVE-2026-48356 is missing. Patched stores on 2.4.8 and earlier get an INFO finding instead of silence. The entry below explains why.
  - `IC-005` CRITICAL if Adobe's August 2026 patch for CVE-2026-71362 is missing.
  - `IC-001` HIGH or CRITICAL on 2.4.4, 2.4.5 and 2.4.6 stores that are behind on security releases and were shown as current.
  - `IC-002` for five Adobe Composer packages fixed in APSB26-237.
  - `IC-024` MEDIUM if the Magento profiler was left on in production mode.
  - `IC-051`, `IC-053` and `IC-054` for calls written with a leading backslash, such as `\shell_exec()`.
  - `IC-910` MEDIUM on Hyvä stores that serve Tailwind source files from `pub/static`.
  - INFO findings that say "not checked" where a check used to stay silent or guess: `IC-010`, `IC-012`, `IC-013`, `IC-021` (when the base URL is not an absolute URL, such as `{{base_url}}`), `IC-922`, `IC-923`, and `IC-090` to `IC-093`.
- **Findings that should clear, because they were wrong:** `IC-010` on stores with a custom admin path in `env.php`, `IC-012` for admins who have 2FA set up, `IC-013` for admins who changed their password in the last 180 days, `IC-021` on stores that use HTTPS everywhere, `IC-921` on stores that switched introspection off in `env.php`, and `IC-922` on stores that keep Magento's limits.
- **If you process the JSON report:** `schema_version` is still `v0`, but some findings changed:
  - `IC-021`: the evidence field `web/cookie/cookie_secure` is gone. `session_cookie_secure`, `base_urls_match` and `unsecure_base_url_scheme` are new.
  - `IC-024`: the evidence field `dev/debug/profiler` is replaced by `var/profiler.flag` and `MAGE_PROFILER`.
  - `IC-921`: `config_path` is now `graphql/disable_introspection`, and `config_source` is new.
  - `IC-010`, `IC-071`, `IC-073` and `IC-922`: titles or evidence fields changed.
  - `IC-061`: there is a second title, "OSV cross-reference incomplete".

  Uploaded reports no longer contain usernames, username hashes or login IP prefixes.
- **The live CVE lookup and the upload report link did not work in v1.3.0 to v1.6.3.** With the lookup on (it is off by default), the package list was sent but the answer was never read, so advisories were missing from the report. After the upgrade a store on an old Magento release can see well over a hundred new `IC-060` findings. A stock 2.4.8 or 2.4.9 store also gets one INFO `IC-061` finding on every scan, because Magento itself includes two packages that cannot be looked up. An upload with more than 500 findings in total is refused, with a message.
- **Using both command-line and scheduled uploads can give two store entries.** ironcart.dev identifies a store by its base URL. A command-line upload with `MAGE_RUN_CODE` set to another store sends that store's URL, while a scheduled upload sends the default store view's URL. To keep one entry, run the command-line upload without `MAGE_RUN_CODE`.
- **The new Recon connection cannot be used yet.** This release contains the sender, but connection keys cannot be created on ironcart.dev yet. Until a key is entered, the sender collects and sends nothing.
- **Back up the files and the database, then run all of these commands in one go.**

  Default mode:

  ```
  composer require ironcartlabs/magento-scan:^1.7.0
  bin/magento setup:upgrade
  bin/magento cache:flush
  ```

  Production mode (list your own locales instead of `en_US`):

  ```
  bin/magento maintenance:enable
  composer require ironcartlabs/magento-scan:^1.7.0
  bin/magento setup:upgrade
  bin/magento setup:di:compile
  bin/magento setup:static-content:deploy en_US
  bin/magento cache:flush
  bin/magento maintenance:disable
  ```

  If the cache is flushed before `setup:upgrade` has run, every page shows a general error page (HTTP 500). The reason, "Please upgrade your database", is only in `var/report` and the logs. In production mode, pages also fail until the static files are deployed.
- **Database:** `setup:upgrade` changes the comments of two columns in the module's tables. No columns or data change.

### Going back to 1.6.3

If the store has no new orders or customers since the update, you can restore the backup you made before it. If Magento's cache is in Redis or Valkey, also flush it as in step 3.

Otherwise, follow these steps in order. Settings and scan history are kept.

1. Stop Magento's cron and wait until no `cron:run` process is left. In production mode, also run `bin/magento maintenance:enable`.
2. Install 1.6.3:

   ```
   composer require ironcartlabs/magento-scan:1.6.3
   ```

3. **Only if Magento's cache is in Redis or Valkey:** flush that database directly. `bin/magento cache:flush` can fail at this point. The values are in `app/etc/env.php` under `cache` > `frontend` > `default` > `backend_options`. If your sessions use the same database number, this logs everyone out.

   ```
   redis-cli -h <server> -p <port> -n <database> flushdb
   ```

   With Valkey, use `valkey-cli` with the same options.
4. Run the setup commands. Leave out the middle two in default mode.

   ```
   bin/magento setup:upgrade
   bin/magento setup:di:compile
   bin/magento setup:static-content:deploy en_US
   bin/magento cache:flush
   ```

5. Delete the module's leftover cron jobs. If you skip this, one of them can keep a `cron:run` process running forever. Add your table prefix if you use one.

   ```
   DELETE FROM cron_schedule WHERE job_code LIKE 'ironcart_scan%';
   ```

6. In production mode, run `bin/magento maintenance:disable`. Start cron again.

### Added

- **Recon sender: `bin/magento ironcart:recon:push` and a daily cron job** ([#254](https://github.com/IronCartLabs/IronCartM2/issues/254)). With a per-store Recon connection key configured, the module posts two signed events to `https://ironcart.dev/api/magento-recon/events`: the Composer package list (names and versions) with the Magento version and edition, and a health event with the module version. Both carry the https base URLs of the store's websites. No admin, customer or order data is sent.
  - **Off until a key is entered**, in `IRONCART_RECON_CONNECTION_KEY` or under **Stores > Configuration > Ironcart > Scan > Recon Connection**. Without a key nothing is collected and no connection is opened. Connection keys are not available on ironcart.dev yet.
  - `--dry-run` prints the exact JSON and sends nothing.
  - The new cron job `ironcart_scan_recon_push` runs daily at 04:20 in the `ironcart_scan` group.
  - The 1.4.0 entry below names the receiving route as `/api/recon/module-event`. The route is `/api/magento-recon/events`.

  Every field that is sent, and what is not, is listed in [docs/RECON.md](docs/RECON.md). The scan report is unchanged (`schema_version` `v0`).
- **IC-001 evidence hint for monthly isolated security patches** ([#221](https://github.com/IronCartLabs/IronCartM2/issues/221)). Since July 2026 Adobe ships security fixes as monthly isolated patch files instead of new `-pN` releases. A store on the latest `-pN` for its line therefore graded INFO "current" even with none of them applied. When the running version is the latest `-pN` and Adobe has published isolated patches for that line and edition since, the IC-001 evidence now carries two keys:
  - `isolated_patches_published_since`, e.g. `["2026-jul", "2026-aug", "2026-sep", "2026-oct"]`;
  - `isolated_patches_message`, which tells the merchant to verify the patches with Adobe's Commerce Version Tool (`vendor/bin/patch-status`).

  **Severity stays INFO.** IC-001 reads only the version string, so it cannot tell whether patch files are applied. Stores behind on `-pN` keep their current grading and get no new keys. The bundled list `MagentoPatchCatalog::ISOLATED_PATCHES` covers APSB26-73 (2026-07-14), APSB26-92 (2026-08-11), APSB26-138 (2026-09-08) and APSB26-153 (2026-10-13). It follows each bulletin's per-edition Solution tables: Magento Open Source has fixes only for 2.4.6 – 2.4.9 in July and August, and for 2.4.7 – 2.4.9 from September on. The report schema is unchanged (`v0`).
- **IC-004: missing Adobe July 2026 patch for CVE-2026-48356 (APSB26-73)** ([#261](https://github.com/IronCartLabs/IronCartM2/issues/261)). CVE-2026-48356 is an unrestricted file upload that needs no login, and CISA lists it as exploited. Adobe fixes it only with isolated patch files, which do not change the Composer version, so IC-001 and IC-002 cannot see it. The new check reads four files the patch changes. Results:
  - **CRITICAL** if any of them still has the old code.
  - **INFO** if the status cannot be determined. This includes 2.4.4-p18 and 2.4.5-p17 stores that look unpatched.
  - **INFO** on patched stores on 2.4.8 and earlier. Adobe states the patch fixes the CVE, but GitHub's advisory links it to a REST upload code change those releases do not have.
  - **No finding** on patched 2.4.9 stores.

  The check does not test the upload endpoint or look for uploaded files.
- **IC-005: missing Adobe August 2026 patch for CVE-2026-71362 (APSB26-92)** ([#300](https://github.com/IronCartLabs/IronCartM2/issues/300)). CVE-2026-71362 needs no login, is rated CVSS 9.1, and is on CISA's list of exploited vulnerabilities. Adobe fixes it only with isolated patch files, which do not change the Composer version, so IC-001 and IC-002 cannot see it. The new check reads one core file the patch changes. Adobe does not say which change in the patch fixes this CVE; the check reads the patch's only change to customer account code. It reports CRITICAL if the patch is missing, INFO if it cannot tell, and nothing if the patch is applied. On 2.4.4-p18 it reports INFO instead of CRITICAL, because Adobe's patch file for that version is not public.
- **IC-002 reports the five Composer packages fixed in APSB26-237** ([#256](https://github.com/IronCartLabs/IronCartM2/issues/256)): `magento/services-id`, `magento/services-connector`, `magento/graph-ql-bff`, `magento/module-saas-common` and `adobe-commerce/module-commerce-aco-exporter`. OSV had no advisory for them when this was written, so the entries come from the Adobe bulletin. Adobe rates the three CVEs medium, and they are exploitable only when "Add Secret Key to URLs" is set to No (the default is Yes).

### Fixed

- **The CVE lookup and the upload read the server's answer again** ([#273](https://github.com/IronCartLabs/IronCartM2/issues/273)). Affected: v1.3.0 to v1.6.3. The shared cURL settings switched off the function that collects the response body, so the module always saw an empty answer.
  - **CVE lookup** (`ironcart_scan/cve/enabled`, off by default): every scan reported `IC-061` "OSV cross-reference unavailable" and never an `IC-060` advisory, although the request was sent and answered. **Expect `IC-060` findings after this update** if the lookup is on. A store on an old Magento release can get well over a hundred. An upload with more than 500 findings in total is refused, with a message.
  - **Upload:** the scan was sent, but the module never read the report link from the answer. When the server reported success, the command printed `Scan uploaded (server returned no view_url).` When an upload limit was reached, the message showed the general pricing page instead of the link from the server.

  Because this code did not run in those releases, the answer is now checked more strictly:
  - Package name and version come from your `composer.lock`, not from the answer. Advisory IDs, scores and links that do not have the expected form are not used, and advisory text is cut to one line of 500 characters without control characters.
  - Packages installed from a branch (`dev-main`, `2.4.x-dev`, `dev-feature/x`) are left out of the lookup, because advisories are listed by release version ([#295](https://github.com/IronCartLabs/IronCartM2/issues/295)). They, and advisories the module cannot read, add an `IC-061` finding "OSV cross-reference incomplete". It names up to 20 of those packages in the local report; an uploaded finding holds only their number.
  - That finding is only INFO when branch packages are all that is missing, and LOW otherwise. Magento's own `composer.lock` for 2.4.8 and 2.4.9 has two, `pdepend/pdepend` and `phpmd/phpmd`, so a stock store with the lookup on gets it on every scan.
  - The report link and the upgrade link are shown only if they are `https://` URLs on the host the upload went to. An upload the server accepted is not sent again when its answer is too large.
- **IC-001 patch catalogue refreshed for the 2.4.4, 2.4.5 and 2.4.6 lines** ([#220](https://github.com/IronCartLabs/IronCartM2/issues/220)). The catalogue stopped at `2.4.4-p12`, `2.4.5-p11` and `2.4.6-p10`, so a store on any of those read as current (INFO) although each line has had five or six security releases since. `MagentoPatchCatalog::RELEASES` adds `2.4.4-p13` – `2.4.4-p18`, `2.4.5-p12` – `2.4.5-p17` and `2.4.6-p11` – `2.4.6-p15`, with dates from Adobe's [Released versions](https://experienceleague.adobe.com/en/docs/commerce-operations/release/versions) page. It also corrects 30 existing dates on these lines (`2.4.4-p3` onward, `2.4.5-p2` onward, `2.4.6-p1` onward). Each was earlier than Adobe's date, usually by one release cycle. For example, `2.4.6-p10` was listed as 2025-02-11 but shipped 2025-04-08. Effects:
  - `2.4.6-p10` now grades CRITICAL, 399 days behind `2.4.6-p15`;
  - the latest release on each line (`2.4.4-p18`, `2.4.5-p17`, `2.4.6-p15`) grades INFO;
  - days-behind figures for older 2.4.4 – 2.4.6 releases change to match the corrected dates.

  `2.4.4-p14` and later and `2.4.5-p15` and later are Adobe Commerce-only extended support releases. Isolated security patch files stay uncatalogued, as in 1.6.3.
- **IC-051, IC-053 and IC-054 now detect fully-qualified calls such as `\shell_exec()`** ([#225](https://github.com/IronCartLabs/IronCartM2/issues/225)). Since PHP 8.0 the tokenizer emits `\shell_exec` as a single `T_NAME_FULLY_QUALIFIED` token, so the shared `TokenScanner::isFunctionCall()` helper, which accepted only `T_STRING`, never matched it on any supported PHP version. These calls produced no finding:
  - IC-053: `\shell_exec()`, `\exec()`, `\passthru()`, `\system()`, `\popen()` and `\proc_open()`;
  - IC-051: `\unserialize()` of a superglobal;
  - IC-054: `\preg_replace()` with an `/e` pattern.

  Code formatted with PHP-CS-Fixer's `native_function_invocation` rule writes every native call this way, and a leading backslash was a one-character evasion. **Expect new findings on modules that use the fully-qualified form.** Multi-segment names such as `\Acme\Lib\exec()` are namespaced functions and are still not flagged.
- **IC-910 now checks the locale directories that static-content deploy writes** ([#225](https://github.com/IronCartLabs/IronCartM2/issues/225)). `setup:static-content:deploy` publishes a theme's `web/` tree to `pub/static/frontend/<Vendor>/<theme>/<locale>/`, so a Hyvä theme's `web/tailwind/tailwind.config.js` ends up at `<locale>/tailwind/tailwind.config.js`. The check only looked at `<Vendor>/<theme>/` and `<Vendor>/<theme>/tailwind/`, which on a standard deploy contain only locale directories. It now also checks `<locale>/` and `<locale>/tailwind/` for `tailwind.config.js`, `tailwind.source.css` and `postcss.config.js`. **Hyvä stores that serve these files from `pub/static` now get the MEDIUM finding.** The walk is still bounded, now at three directory levels.
- **Scheduled uploads send the storefront URL, not a custom admin domain** ([#266](https://github.com/IronCartLabs/IronCartM2/issues/266)). Magento cron runs with the admin store as the current store, and **Use Custom Admin URL** saves the admin URL as that store's base URL. A scheduled scan would therefore have uploaded the admin domain as `store.base_url`. The IC-020 evidence would have carried it too, and the storefront CSP probe (IC-080 to IC-085) would have requested the admin domain and recorded it as `probed_url`. All three now use the storefront: the current store, or the default store view when the current store is the admin store. No released version sent this, because the upload job was never scheduled before this release ([#243](https://github.com/IronCartLabs/IronCartM2/issues/243)). Uploads from the command line keep the `base_url` they had.
- **IC-021 and IC-022 judge the storefront in a scheduled scan** ([#272](https://github.com/IronCartLabs/IronCartM2/issues/272)). Both checks read the admin store's settings when Magento cron ran the scan. With **Use Custom Admin URL** on, IC-021 (session cookie flags) compared the admin URL with itself and could stay silent while the storefront cookie was not `Secure`. Both checks also missed values saved per website or store view. A scheduled scan now gives the same IC-021 and IC-022 results as `bin/magento ironcart:scan`. Command-line results do not change.
- **The scheduled scan and the queue drain were never scheduled** ([#243](https://github.com/IronCartLabs/IronCartM2/issues/243)). `etc/crontab.xml` puts `ironcart_scan_upload_cron` and `ironcart_scan_consumer_drain` in the `ironcart_scan` cron group, but no release from 1.2.0 to 1.6.3 shipped `etc/cron_groups.xml`. Magento creates no `cron_schedule` rows for an undeclared group, so with **Continuous Monitoring** enabled nothing ran and nothing was uploaded, with no error anywhere. The group is now declared and runs in its own process. **If you enabled Continuous Monitoring on an earlier version, it starts running on its schedule after this upgrade.**
- **The queue-drain cron job exits when nothing is queued** ([#249](https://github.com/IronCartLabs/IronCartM2/issues/249)). `ironcart_scan_consumer_drain` now runs every minute for the first time. With an empty queue it does one database lookup and stops. The `ironcartScanRunConsumer` consumer has a one-second idle limit, so consumers started by Magento's `consumers_runner`, or by a supervisor with `--max-messages`, also exit when the queue is empty. A supervisor without `--max-messages` is unaffected.
- **Run Scan Now works from the module's cron job with the `file`, `cache` and `zookeeper` lock providers** ([#249](https://github.com/IronCartLabs/IronCartM2/issues/249)). The job held a lock that its own scan handler needed, so it would have put every queued scan back on the queue.
- **A scan waiting for another scan no longer floods the message queue** ([#270](https://github.com/IronCartLabs/IronCartM2/issues/270)). When two **Run Scan Now** scans overlapped, the waiting one could be put back on the queue up to 10,000 times, adding rows to Magento's queue tables and lines to its logs. It now waits for the running scan, and goes back on the queue at most about once a minute.
- **Uploads reported module version 1.2.0 at every release** ([#243](https://github.com/IronCartLabs/IronCartM2/issues/243)). The payload `source`, `store.module_version` and the User-Agent came from a literal in `etc/di.xml`. They now carry the installed version from `etc/module.xml`. Every upload from 1.2.0 to 1.6.3 was sent labelled 1.2.0.
- **Cron no longer logs "cron upload succeeded" when Scan Upload is off** ([#243](https://github.com/IronCartLabs/IronCartM2/issues/243)). It logs a warning that the scan ran and nothing was sent.
- **`bin/magento setup:db:status` is clean after `setup:upgrade`** ([#298](https://github.com/IronCartLabs/IronCartM2/issues/298)). In every earlier release it always asked for another `setup:upgrade`, because two column comments contained a backslash that MySQL drops.
- **IC-010** no longer reports the default `/admin` frontname for stores whose frontname is set in `app/etc/env.php` (`backend/frontName`) ([#240](https://github.com/IronCartLabs/IronCartM2/issues/240)). Expect HIGH findings to become INFO on those stores. **Evidence change:** `evidence.frontname` is present only when the frontname is the default `admin`, and `source` says where the frontname was read from. A customised admin path is no longer recorded in the report or uploaded; earlier releases wrote it to the report and sent it in uploads for stores that use a custom admin path (`admin/url/custom_path`).
- **IC-012** reads 2FA enrolment from `Magento_TwoFactorAuth` instead of two `admin_user` columns that do not exist ([#240](https://github.com/IronCartLabs/IronCartM2/issues/240)). Previously every active admin was reported as unenrolled. Expect CRITICAL and HIGH findings to clear for enrolled admins, and an INFO "not checked" finding where the module is disabled. If no 2FA provider is required in the store's configuration, every admin still counts as unenrolled.
- **IC-013** reads the last password change from `admin_passwords.last_updated` instead of a column that does not exist ([#240](https://github.com/IronCartLabs/IronCartM2/issues/240)). Previously it flagged any admin account older than 180 days. Expect findings to clear for accounts whose password was changed within 180 days.
- **IC-021** no longer requires `web/cookie/cookie_secure`, a config path Magento does not have ([#240](https://github.com/IronCartLabs/IronCartM2/issues/240)). Previously the finding fired on every store. It now flags a store when `web/cookie/cookie_httponly` is off, or when `web/unsecure/base_url` and `web/secure/base_url` are not the same `https://` URL, the condition under which Magento marks the session cookie `Secure`. Expect the HIGH finding to clear on all-HTTPS stores.
- **IC-024** detects the profiler the way Magento enables it: `var/profiler.flag` or the `MAGE_PROFILER` server variable ([#240](https://github.com/IronCartLabs/IronCartM2/issues/240)). It previously read `dev/debug/profiler`, which nothing uses, and could not fire. Expect a new MEDIUM finding on production stores that left the profiler on.
- **IC-921** reads `graphql/disable_introspection` from `app/etc/env.php`, the key Magento uses, instead of a config path that does not exist ([#240](https://github.com/IronCartLabs/IronCartM2/issues/240)). PWA Studio stores that disabled introspection in `env.php` are no longer flagged.
- **IC-922** reads the query depth and complexity limits from the `QueryComplexityLimiter` DI arguments instead of two config paths that do not exist ([#240](https://github.com/IronCartLabs/IronCartM2/issues/240)). Previously it fired on every PWA Studio store. Expect the MEDIUM finding to clear unless a module's `di.xml` raises a limit above Magento's own defaults or disables the depth limit. Magento's own defaults: depth 20; complexity 300 up to 2.4.7 and 1000 from 2.4.8. Evidence rows use `di_argument` in place of `config_path`.
- **IC-923** reports "not checked" at INFO when the `Graycore_Cors` module is not enabled ([#240](https://github.com/IronCartLabs/IronCartM2/issues/240)). `web/graphql/cors_allowed_origins` is that module's setting, not a Magento one. PWA Studio stores without the module gain one INFO finding.
- **IC-071 and IC-073 say that file integrity was not checked** ([#236](https://github.com/IronCartLabs/IronCartM2/issues/236)). No core-file or Composer reference manifest has shipped in any release, so IC-070 and IC-072 have never run. Scans reported "manifest not available" with `reason: unsupported_version`, which read as if only that store's version was uncovered. The findings are now titled "Core file integrity not checked: no reference manifest for Magento <version>" and "Composer package integrity not checked: no reference manifest for Magento <version>", and carry `evidence.checked = false`, `evidence.bundled_versions`, a plain-language `evidence.note` and `evidence.reason = "no_manifests_bundled"`. IDs, severity (LOW) and remediation URLs are unchanged.

### Changed

- **The module now says that hosted uploads need Recon** ([#257](https://github.com/IronCartLabs/IronCartM2/issues/257)). The README, `docs/UPLOAD.md`, the admin help text and the command-line messages told users to sign up at ironcart.dev/scanner for an upload token, but no token was issued there. Uploading needs a Recon subscription, and Ironcart issues upload tokens to subscribers on request, through https://ironcart.dev/contact. Without a token, a scan only writes the local report. The "Upgrade to Pro" line after a successful upload, and the matching admin notification from the scheduled upload, are removed. What is uploaded, when and to which host stays the same.
- **IC-090, IC-091, IC-092 and IC-093** report "not checked" at INFO when `Magento_AdobeCommerceWebhooks` is enabled but its hooks cannot be read, instead of returning nothing ([#240](https://github.com/IronCartLabs/IronCartM2/issues/240)). Stores using Adobe Commerce Webhooks can expect up to four new INFO findings. Stores without the module see no change.
- **README and manifest docs no longer claim bundled reference manifests** ([#236](https://github.com/IronCartLabs/IronCartM2/issues/236)). Core-file and Composer-package integrity are documented as not active until manifests ship. The 1.1.0 entries for IC-070 to IC-072 describe the design, not what was released.
- **README starts with installation and lists every check** ([#232](https://github.com/IronCartLabs/IronCartM2/issues/232)). `composer.json` gains five search keywords.
- **`etc/module.xml` `setup_version`** bumped from `1.6.3` to `1.7.0`.
- **`composer.json` `extra.module-version`** bumped from `1.6.3` to `1.7.0`. Kept in sync with `etc/module.xml`.

### Security

- **No admin username, and no value derived from one, is uploaded any more** ([#243](https://github.com/IronCartLabs/IronCartM2/issues/243)). Two things left the store that should not have:
  - In 1.2.0 to 1.6.3, `bin/magento ironcart:scan --include-usernames --upload` sent the plaintext admin usernames in IC-011, IC-012, IC-013 and IC-014 evidence to ironcart.dev. That was not documented, and the upload path's own guard was meant to stop it: it rejected a key named `admin_username`, while the checks write `username` and `usernames`.
  - In 1.4.0 to 1.6.3, every upload that included an IC-014 finding carried truncated, unsalted SHA-256 hashes of admin usernames and the `/24` or `/48` prefixes of admin login IP addresses. A common username such as `admin` can be recognised from such a hash.

  Now any evidence key whose name contains `username`, hashes included, is removed from every upload, and the admin audit (IC-014) is uploaded as counts and flags only: how many admins were created, modified or had a password reset, how many distinct login IP prefixes were seen, how many logins fell outside business hours, plus the lookback window and the configured business hours. A payload that still carries anything else is refused. There is no option that turns this off.

  `--include-usernames` still adds usernames to the local report, and IC-014 still lists hashes and IP prefixes there. Admin user IDs (IC-012) are uploaded as before. **If you uploaded a scan from an earlier version, admin username hashes and login IP prefixes from it were sent to ironcart.dev if it had an IC-014 finding, and plaintext admin usernames too if you used both flags.**

### Install

```
composer require ironcartlabs/magento-scan:^1.7.0
bin/magento setup:upgrade
bin/magento setup:di:compile                    # production mode only
bin/magento setup:static-content:deploy en_US   # production mode only; list your own locales
bin/magento cache:flush
```

Updating a live store from an earlier version? Follow "Before you upgrade" above.

## [1.6.3] - 2026-11-16

Adds IC-003 for the exploited-in-the-wild CVE-2026-75650 (APSB26-146) and
refreshes the data behind the two patch-level checks. Before this release, IC-001
graded **every Magento 2.4.8 and 2.4.9 store as INFO**, however far behind it
was, because the bundled patch catalogue stopped at `2.4.7-p5` (2025-04-08).
For the same reason it also read `2.4.7-p5` as current. IC-002's OSV snapshot
was five months stale. Apart from the new IC-003 check and the unit-level
fixes listed below, no CLI, config or report-schema field changed.
**Expect more IC-001, IC-002 and IC-003 findings after upgrading.** That is the fix
working, not a regression.

### Added

- **IC-003: missing Adobe hotfix for CVE-2026-75650 (APSB26-146)** ([#207](https://github.com/IronCartLabs/IronCartM2/issues/207)). CVE-2026-75650 is an unauthenticated, CVSS 10.0 template-engine RCE that Adobe confirmed as exploited in the wild. Adobe ships the fix as the isolated patch `VULN-39341`, not as a Composer release, and APSB26-153 (`2.4.x-2026-oct`) still says to apply it separately. IC-001 and IC-002 therefore cannot see it. The new check reads four files the hotfix changes: `vendor/magento/framework/View/Element/BlockFactory.php`, `vendor/magento/module-backend/Model/Widget/Grid/Row/UrlGeneratorFactory.php`, `vendor/magento/framework/Webapi/ErrorProcessor.php` and `pub/errors/processor.php`. In each file it matches one line the hotfix removes and one line it adds. The markers come from all 10 published `VULN-39341` variants (2.4.4-p18 through 2.4.9), whose changed lines are byte-identical, so the result does not depend on the Magento line. Results:
  - **CRITICAL** if any file still has the pre-hotfix code. This includes a `pub/errors/processor.php` reverted by a later `composer install`.
  - **No finding** if all four files are patched.
  - **INFO** if a file is missing, customised, or the install is not a `vendor/` layout.

  The remediation text points to the Adobe KB and says Adobe also requires rotating the encryption key. The check states that it does not verify key rotation. No Adobe patch files are bundled; only single-line markers are.

### Fixed

- **IC-001 patch catalogue refreshed for the 2.4.7, 2.4.8 and 2.4.9 lines** ([#206](https://github.com/IronCartLabs/IronCartM2/issues/206)). `MagentoPatchCatalog::RELEASES` adds `2.4.7-p6` – `2.4.7-p10`, `2.4.8` – `2.4.8-p5` and `2.4.9`, with dates from Adobe's [Released versions](https://experienceleague.adobe.com/en/docs/commerce-operations/release/versions) page. It also corrects the `2.4.7` GA date (2024-03-12 → 2024-04-09). Effects:
  - a 2.4.8.x store behind `2.4.8-p5` now grades HIGH or CRITICAL instead of INFO;
  - a 2.4.9 store grades INFO with `latest_known_in_line: 2.4.9`;
  - `2.4.7-p5` now reports `2.4.7-p10` as the latest in its line.

  Adobe's monthly **isolated security patch files** (Jul–Oct 2026, labelled like `2.4.9-2026-sep` in bulletins) are intentionally **not** catalogued. They are applied as patch files and never change the installed `magento/product-community-edition` version, and the labels do not order correctly under `version_compare()`. IC-001 therefore cannot tell whether one is applied. File-level detection of the CVE-2026-75650 hotfix is tracked in [#207](https://github.com/IronCartLabs/IronCartM2/issues/207).
- **IC-002 OSV snapshot regenerated** from the OSV.dev Packagist dump (`generated_at: 2026-10-21`, 273 advisories, ~166 KB against the 500 KB cap). The previous hand-curated file had 22 entries, and 19 of their GHSA IDs are not in OSV's Packagist data. The new file follows the `data/README.md` procedure. Its seed list is every package in `magento/magento2`'s own `composer.lock` at `2.4.7-p10`, `2.4.8-p5` and `2.4.9`, plus `magento/*` core packages. Core advisories that GHSA files under `magento/community-edition` are remapped to `magento/product-community-edition`, and ranges are clipped per release line. The rules are documented in `data/README.md`. The latest release on each supported line (2.4.4-p18 … 2.4.9) produces no core-Magento IC-002 finding. Third-party findings (Symfony, Guzzle, phpseclib, Composer, …) depend on what the merchant's own `composer.lock` resolved.
- **Licence verifier: a JSON-array payload now fails as `malformed`, not `missing_field`** ([#218](https://github.com/IronCartLabs/IronCartM2/issues/218)). `LicenseVerifier::verify()` decoded the payload segment with `json_decode(..., true)`, so a JSON array such as `[1,2,3]` became a PHP array, passed the "is this an object" guard, and fell through to field validation. The payload is now decoded as an object and anything that is not a JSON object returns `REASON_MALFORMED`, matching the `Array.isArray` guard in the IronCartWeb signer (`lib/license/sign.ts`). Such a blob was already rejected before; only the reason code changes. An empty object `{}` still returns `missing_field`, as on the signer side.
- **`IgnorePatterns::fromLists()` no longer always throws** ([#218](https://github.com/IronCartLabs/IronCartM2/issues/218)). The in-memory factory built the instance with `new self(__FILE__)`, so the constructor parsed `IgnorePatterns.php` itself as the JSON whitelist and threw `RuntimeException: Integrity ignore file IgnorePatterns.php is not valid JSON`. It now skips the constructor and reads no file. No production code path calls `fromLists()` (DI builds `IgnorePatterns` through its constructor and the bundled `etc/integrity-ignore.json`), so scan output is unchanged.

### Changed

- **`etc/module.xml` `setup_version`** bumped from `1.6.2` to `1.6.3`.
- **`composer.json` `extra.module-version`** bumped from `1.6.2` to `1.6.3`. Kept in sync with `etc/module.xml`.

### Notes

- Adobe's APSB26-146 (CVE-2026-75650) and APSB26-153 fixes ship only as isolated patch files with no fixed Composer version, so they cannot be represented as OSV `fixed` ranges. They are also not yet in OSV's Packagist data. CVE-2026-75650 is covered by file signature in IC-003 instead.
- Catalogue entries for the 2.4.4 – 2.4.6 lines were not refreshed in this release (out of scope for #206). A follow-up is noted on the issue.
- Tracking epic: [IronCartLabs/IronCartWeb#884](https://github.com/IronCartLabs/IronCartWeb/issues/884).

### Install

```
composer require ironcartlabs/magento-scan:^1.6.3
bin/magento setup:upgrade
bin/magento setup:di:compile && bin/magento cache:flush
```

## [1.6.2] - 2026-06-19

Critical admin-recovery patch. On every release that shipped the admin UI
(`v1.0.0-alpha.1` through `v1.6.1`), enabling the module **breaks the entire
Magento admin** — every core UI grid (CMS Pages, CMS Blocks, Customers, Sales
Orders, …) fails to render with `The "<name>_data_source" data source isn't
registered`, not just the module's own Scan pages. **All merchants on any
prior version should upgrade to `>=1.6.2`** — see the remediation steps below.
No `Check/`, CLI, config, or report-schema surface changed; the only change is
a DI-scope move plus the version bump.

### Fixed

- **Module wipes all 43 core admin-grid data sources — `CollectionFactory.collections` moved from adminhtml scope to global `etc/di.xml`** ([#204](https://github.com/IronCartLabs/IronCartM2/issues/204)). The module declared its two grid data sources (`ironcartscan_run_listing_data_source`, `ironcartscan_finding_listing_data_source`) on `Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory`'s `collections` array argument **in the `adminhtml` scope** (`etc/adminhtml/di.xml`). Magento core registers all 43 of its grid data sources on that **same** argument in the **global** scope (`vendor/magento/module-ui/etc/di.xml`). At runtime the ObjectManager layers the area config over global via `array_replace` keyed by argument name — at the `collections` argument level, **not** a deep merge of the array's items. So the adminhtml-scope `collections` array (our 2 entries) wholesale-replaced the global array (core's 43 entries), and every core admin grid lost its data source. Field-confirmed on a production merchant site: the entire admin became unusable. Introduced in #28 (commit `92b20ec`) and present in **every published release with the admin UI, `v1.0.0-alpha.1` through `v1.6.1`** — the `v1.5.1` packaging fix (#192) and the `v1.6.x` platform-widening did not address it. The fix is a pure DI-scope move: the `<type ...CollectionFactory>` block relocates verbatim (same data-source names, same collection classes) from `etc/adminhtml/di.xml` to global `etc/di.xml`, where its two entries merge alongside core's instead of replacing them. The items are lazy `name → classname` string mappings, never instantiated outside an admin grid render, so global scope is harmless for storefront / frontend / API DI graphs — which is exactly why core registers every admin grid collection in global `di.xml`. The `MessageList` block stays in `etc/adminhtml/di.xml` (correctly scoped — core registers MessageList messages in adminhtml scope too, so it merges there).

  **Merchant remediation:**

  1. Upgrade to `>=1.6.2`: `composer require ironcartlabs/magento-scan:^1.6.2` (or `composer update ironcartlabs/magento-scan`).
  2. Rebuild the DI graph and clear caches: `bin/magento setup:di:compile` then `bin/magento cache:flush`.
  3. Reload the admin — the core grids resolve again.

### Changed

- **`etc/module.xml` `setup_version`** bumped from `1.6.1` to `1.6.2`. Read at runtime to construct the `IronCart-Scan/<version>` User-Agent on outbound HTTP surfaces.
- **`composer.json` `extra.module-version`** bumped from `1.6.1` to `1.6.2`. Kept in sync with `etc/module.xml`.

### Notes

- DI-scope move only — no PHP source, `ui_component` XML, collection class, ACL resource, cron job, or report-schema field changed. Findings output is byte-identical to `1.6.1`.
- Why CI never caught it: the integration suite does not boot the adminhtml DI scope and render a **core** grid (e.g. CMS Pages) with the module enabled. The module's own grids would also fail, but nothing asserts a core grid resolves post-install. An integration-test guard is tracked as follow-up on [#204](https://github.com/IronCartLabs/IronCartM2/issues/204).
- Tracking epic: [IronCartLabs/IronCartWeb#884](https://github.com/IronCartLabs/IronCartWeb/issues/884).

### Install

```
composer require ironcartlabs/magento-scan:^1.6.2
bin/magento module:enable IronCart_Scan
bin/magento setup:upgrade
bin/magento setup:di:compile && bin/magento cache:flush
```

## [1.6.1] - 2026-06-13

Patch release fixing a PHP 8.5 runtime regression that aborted
`ironcart:scan` on the platform `1.6.0` had just advertised support for.
No constraint arms, check classes, CLI surface, or config changed — the
only source change since `1.6.0` is the removal of three no-op
`curl_close()` calls. Every previously supported cell (Magento 2.4.4 –
2.4.9 × PHP 8.1 – 8.5) stays installable and behaviourally identical.

### Fixed

- **`ironcart:scan` aborts on PHP 8.5 — removed deprecated `curl_close()` calls from the three cURL clients** ([#196](https://github.com/IronCartLabs/IronCartM2/issues/196), [#201](https://github.com/IronCartLabs/IronCartM2/pull/201)). PHP 8.5 deprecates `curl_close()` (a no-op since PHP 8.0, when cURL handles became `\CurlHandle` objects that free on GC). Magento's error handler escalates the call-time `E_DEPRECATED` to a thrown exception, so on a PHP 8.5 runtime any scan that exercised an outbound cURL surface — IC-060 OSV CVE proxy (`Check/Cve/CurlCveProxyClient`), IC-080..IC-085 CSP probe (`Check/Runtime/Csp/CurlCspProbeClient`), or `--upload` (`Check/Upload/CurlUploadClient`) — aborted mid-run. `1.6.0` advertised PHP 8.5 support (composer constraint, README, GitHub Release, ironcart.dev announce post) but shipped the broken call, so every merchant installing `1.6.0` on Magento 2.4.9 × PHP 8.5 hit the abort. The three clients now drop the explicit `curl_close()` and let the handle free on scope exit; an inline comment at each former call site records why. The failure was invisible to `php -l` / phpcs because it is call-time only — the PHP 8.5 CI cell added in #201 (run 27453062637) caught it deterministically.

### Notes

- Constraint arms (`require.php`, `require.magento/framework`) are unchanged from `1.6.0`. This is a release-only follow-up to `1.6.0` carrying a single source fix.
- No `Check/` logic, ACL resource, DI binding, cron job, CLI command, or report-schema field changed beyond the `curl_close()` removals. Findings output is byte-identical to `1.6.0` on any runtime where `1.6.0` did not abort.
- Tracking epic: [IronCartLabs/IronCartWeb#884](https://github.com/IronCartLabs/IronCartWeb/issues/884).

### Install

```
composer require ironcartlabs/magento-scan:^1.6
bin/magento module:enable IronCart_Scan
bin/magento setup:upgrade
```

PHP 8.5 runtimes must install `>=1.6.1` — `1.6.0` aborts mid-scan on the
first outbound cURL surface.

## [1.6.0] - 2026-06-13

Platform-widening release for Magento 2.4.9 (GA 2026-05-12) and PHP
8.5. Strictly additive over `1.5.1` from the merchant install
perspective: no removed or renamed CLI / class / config / DI surface,
no behavioural changes, no new outbound network surface. Every
previously supported cell (Magento 2.4.4 – 2.4.8 × PHP 8.1 – 8.4)
stays installable.

### Changed

- **`composer.json` `require.php`** widened from `~8.1.0||~8.2.0||~8.3.0||~8.4.0` to `~8.1.0||~8.2.0||~8.3.0||~8.4.0||~8.5.0` ([#194](https://github.com/IronCartLabs/IronCartM2/issues/194)). Magento 2.4.9 dropped PHP 8.1 / 8.2 from its own platform constraint; the module keeps both arms for the older Magento lines.
- **`etc/module.xml` `setup_version`** bumped from `1.5.1` to `1.6.0`. Read at runtime to construct the `IronCart-Scan/<version>` User-Agent on outbound HTTP surfaces.
- **`composer.json` `extra.module-version`** bumped from `1.5.1` to `1.6.0`. Kept in sync with `etc/module.xml`.
- **`README.md`** install requirement line now lists PHP 8.5; Compatibility section adds the Magento 2.4.9 row (PHP 8.3 / 8.4 / 8.5) and the PHP 8.5 matrix column.

### Notes

- **`require.magento/framework` is intentionally unchanged.** Verified against the [`magento/magento2` `2.4.9` tag](https://github.com/magento/magento2/blob/2.4.9/composer.json): Magento 2.4.9 ships `magento/framework` **103.0.9** (not a new major), which the existing `^103.0` arm already satisfies. The PHP constraint was the only installation blocker for 2.4.9.
- No `Check/`, `Console/`, `Controller/`, `Model/`, or `etc/di.xml` source touched. The runtime is unchanged: every check class, ACL resource, DI binding, cron job, and CLI command behaves byte-identically to `1.5.1`.
- The whole module PHP surface (`php -l` recursive parse check + phpcs Magento2 via `magento/magento-coding-standard` ^39, the first major to declare PHP 8.5) was validated under a PHP 8.5 runtime, mirroring the PHP 8.4 validation contract from [#151](https://github.com/IronCartLabs/IronCartM2/issues/151) / [#161](https://github.com/IronCartLabs/IronCartM2/issues/161). No PHP 8.5 deprecations or parse errors found.
- Magento 2.4.9 CI matrix cells (PHP 8.4 / 8.5) land separately via [#196](https://github.com/IronCartLabs/IronCartM2/issues/196), unblocked by this release's constraint widening.
- Tracking epic: [IronCartLabs/IronCartWeb#884](https://github.com/IronCartLabs/IronCartWeb/issues/884).

### Install

```
composer require ironcartlabs/magento-scan:^1.6
bin/magento module:enable IronCart_Scan
bin/magento setup:upgrade
```

## [1.5.1] - 2026-06-12

Critical packaging fix. `composer require ironcartlabs/magento-scan` on
a standard Magento 2 project (all releases `v1.0.0`–`v1.5.0`) could
crash the site and CLI with `Component 'IronCart_Scan' has been already
defined`. **All merchants should upgrade to `>=1.5.1`** — see the
remediation steps below.

### Fixed

- **Duplicate `IronCart_Scan` registration breaks composer installs — legacy `extra.map` removed from `composer.json`** ([#192](https://github.com/IronCartLabs/IronCartM2/issues/192)). Since the bootstrap commit, `composer.json` shipped two registration mechanisms at once: the standard vendor autoload (`autoload.files: ["registration.php"]` + PSR-4) **and** a legacy `extra.map: [["*", "IronCart/Scan"]]`. Magento projects ship the composer plugin `magento/magento-composer-installer`, which acts on `type: magento2-module` packages carrying a `map` and copies the whole package into `app/code/IronCart/Scan` during `composer install`. Magento then registers the module from `vendor/` (composer autoload) *and* from `app/code/` (`NonComposerComponentRegistration`), and `ComponentRegistrar` throws `Component 'IronCart_Scan' has been already defined` — site and CLI both down. Field-confirmed on a production merchant site. The `extra.map` entry is removed; a composer install now registers the module exactly once, from `vendor/ironcartlabs/magento-scan`.

  **Merchant remediation:**

  1. Upgrade to `>=1.5.1`: `composer require ironcartlabs/magento-scan:^1.5.1` (or `composer update ironcartlabs/magento-scan`).
  2. Delete any stale copy left behind by earlier versions: `rm -rf app/code/IronCart/Scan`.
  3. Redeploy / `bin/magento setup:upgrade`.

  Note: on `<=1.5.0`, deleting `app/code/IronCart/Scan` alone is **not** a durable fix — `composer install` re-creates the copy on every fresh build/release directory. The upgrade to `>=1.5.1` is required.

- **Concurrent-drain race between Magento core's `consumers_runner` and the module-owned `ironcart_scan_consumer_drain` cron** ([#155](https://github.com/IronCartLabs/IronCartM2/issues/155)). `IronCart\Scan\Model\ScanRunConsumer::process()` now try-locks the same `ironcart_scan_consumer_drain` named lock that the cron job uses (0s timeout). If a competing consumer process holds the lock, the handler re-publishes its message back to the `ironcart.scan.run` topic and ACKs cleanly so the queue framework does not mark it failed; only one process executes `checkRegistry->runAll()` at a time across all drivers. The stuck-QUEUED admin notice (`Model/Notification/ConsumerStalledMessage::getText()`) no longer recommends enabling the `consumers_runner` cron group as a remediation — `bin/magento cron:install` is the canonical fix because the module-owned drain job is now race-safe regardless of operator-side `consumers_runner` config.

### Changed

- **`etc/module.xml` `setup_version`** bumped from `1.5.0` to `1.5.1`. Read at runtime to construct the `IronCart-Scan/<version>` User-Agent on outbound HTTP surfaces.
- **`composer.json` `extra.module-version`** bumped from `1.5.0` to `1.5.1`. Kept in sync with `etc/module.xml`.

### Notes

- The packaging fix is composer-manifest-only; the #155 consumer-drain fix is the only PHP source change since `1.5.0`. No removed or renamed CLI / class / config / DI surface, no new outbound network surface.
- Why CI never caught the duplicate registration: the docker sandbox installs the module by copying source straight into `app/code`, so the vendor-vs-`app/code` collision cannot occur there. A regression guard is tracked as follow-up on [#192](https://github.com/IronCartLabs/IronCartM2/issues/192).

### Install

```
composer require ironcartlabs/magento-scan:^1.5.1
bin/magento module:enable IronCart_Scan
bin/magento setup:upgrade
```

## [1.5.0] - 2026-05-23

Platform-widening release. Strictly additive over `1.4.0` from the
merchant install perspective: no removed or renamed CLI / class /
config / DI surface, no behavioural changes, no new outbound network
surface. Adds PHP 8.4 and Magento 2.4.8 (framework 103.0.8) to the
supported platform matrix so merchants on the latest Adobe-supported
stack can `composer require ironcartlabs/magento-scan` without the
platform-check rejection.

### Changed

- **`composer.json` `require.php`** widened from `~8.1.0||~8.2.0||~8.3.0` to `~8.1.0||~8.2.0||~8.3.0||~8.4.0` ([#154](https://github.com/IronCartLabs/IronCartM2/issues/154)). PHP 8.1 / 8.2 / 8.3 remain supported; attrition off the older lines is a separate decision once merchant telemetry justifies it.
- **`composer.json` `require.magento/framework`** widened from `^103.0` to `^103.0 || ^104.0` ([#154](https://github.com/IronCartLabs/IronCartM2/issues/154)). *Correction (2026-11-28, [#243](https://github.com/IronCartLabs/IronCartM2/issues/243)):* this entry originally said Magento 2.4.8 ships `magento/framework` on a 104.x major. It does not. The `magento/magento2` tags pin `magento/framework` 103.0.4 (2.4.4) through 103.0.8 (2.4.8) and 103.0.9 (2.4.9), so every supported Magento line resolves through the `^103.0` arm and the `^104.0` arm matches no released Magento version.
- **`etc/module.xml` `setup_version`** bumped from `1.4.0` to `1.5.0`. Read at runtime to construct the `IronCart-Scan/<version>` User-Agent on outbound HTTP surfaces.
- **`composer.json` `extra.module-version`** bumped from `1.4.0` to `1.5.0`. Kept in sync with `etc/module.xml`.
- **`README.md`** install requirement line now lists PHP 8.4; Compatibility section adds the Magento 2.4.8 / PHP 8.4 CI row and a per-version support matrix table.

### Notes

- No `Check/`, `Console/`, `Controller/`, `Model/`, or `etc/di.xml` source touched. The runtime is unchanged: every check class, ACL resource, DI binding, cron job, and CLI command behaves byte-identically to `1.4.0`.
- The 2.4.8 × PHP 8.4 cell is already green on the `integration` matrix in `.github/workflows/ci.yml` against the v0 report shape and the IC-072 composer-lock baseline; this release only changes the published platform-version constraints.
- Tracking epic: [IronCartLabs/IronCartWeb#884](https://github.com/IronCartLabs/IronCartWeb/issues/884).

### Install

```
composer require ironcartlabs/magento-scan:^1.5
bin/magento module:enable IronCart_Scan
bin/magento setup:upgrade
```

## [1.4.0] - 2026-05-19

The v6 + Recon Phase 7 module wave. Folds the Hyvä-specific check pack,
the PWA Studio check pack, and the Recon Phase 7 module-side checks
(file-integrity baseline, env.php Recon-grade permissions sweep, recent
admin-actions audit) into one tag on top of `1.3.0`. Strictly additive
from the merchant install perspective — no removed or renamed CLI /
class / config surface; upgrades are `composer update
ironcartlabs/magento-scan && bin/magento setup:upgrade`. Non-Hyvä /
non-PWA / free-tier installs see byte-identical scan output to `1.3.0`
because the new Hyvä, PWA-Studio, and Recon checks all short-circuit to
zero findings on the detector-says-no / no-license path.

> **Packaging note (per resolved Recon 7.0 decision, [IronCartWeb#1184](https://github.com/IronCartLabs/IronCartWeb/issues/1184)).**
> Recon Phase 7 ships inside the existing `ironcartlabs/magento-scan`
> Packagist package — no separate `magento-recon` repo, no second
> Packagist submission. Recon-only checks are runtime-gated via the
> Ed25519 `LicenseConfig` plumbing landed in v1.3.0 (#111); free-tier
> installs see them silently no-op.

### Added — Hyvä check pack

- **`Check/Hyva/HyvaDetector`** ([#125](https://github.com/IronCartLabs/IronCartM2/issues/125)). Shared, DI-singleton detector composing `ModuleListInterface` (looks for the `Hyva_Theme` module) and the existing `ComposerLockReader` (looks for `hyva-themes/*` packages in `composer.lock`). Either signal flips the storefront into Hyvä mode for the IC-9xx pack; the detection record is memoised for the lifetime of the scan run so the three Hyvä-aware checks pay the lookup cost once.
- **IC-910 — Tailwind / postcss config exposed under `pub/static`** ([#125](https://github.com/IronCartLabs/IronCartM2/issues/125)). Walks `<magento_root>/pub/static/frontend/<vendor>/<theme>/` two levels deep looking for `tailwind.config.js`, `tailwind.source.css`, and `postcss.config.js` (both at the theme root and inside the `tailwind/` subdir Hyvä's default theme uses). Severity MEDIUM; remediation at `https://ironcart.dev/docs/checks/IC-910`. Read-only filesystem walk, bounded so a wrecked deploy with hundreds of stale theme directories does not blow the scan timeout.
- **IC-911 — Hyvä Checkout CSP whitelist hash drift** ([#125](https://github.com/IronCartLabs/IronCartM2/issues/125)). Parses the merchant's `app/etc/csp_whitelist.xml` for every `sha256` hash under `<policy id="script-src">` and compares against the bundled `etc/manifests/hyva-checkout/<version>.json` for the installed `hyva-themes/magento2-hyva-checkout` version. Hashes whitelisted but not in the manifest surface as MEDIUM findings. When the installed checkout version is newer than every bundled manifest, IC-911 emits a single LOW informational finding pointing at the manifest-refresh path (`bin/refresh-osv-snapshot.php` cadence). No network call — the manifest ships in-repo. Manifest seed at `etc/manifests/hyva-checkout/1.1.16.json` (placeholder hashes; first real Hyvä Checkout release the manifest covers will replace them).
- **IC-912 — Hyvä module version drift** ([#125](https://github.com/IronCartLabs/IronCartM2/issues/125)). Cross-references every installed `hyva-themes/*` composer package against the bundled `etc/manifests/hyva-modules/min-versions.json` floor manifest. Packages below the floor emit one finding each; severity is HIGH when the floor row is tagged `"security": true` (set because of a published advisory) and MEDIUM otherwise. Packages with no manifest row are silently skipped — IC-002 / IC-060 already provide CVE-driven coverage for the long tail. No network call; refresh path is the same `bin/refresh-osv-snapshot.php` flow as IC-002.
- **IC-913 — Hyvä template references Alpine.js from a public CDN** ([#129](https://github.com/IronCartLabs/IronCartM2/issues/129)). Walks `app/design/frontend/` and `vendor/hyva-themes/` (bounded to 6 directory levels and 2000 files per root) for `.phtml` / `.html` templates that load Alpine.js from a public JS CDN (jsdelivr, unpkg, cdnjs, esm.sh, jspm, skypack). Severity MEDIUM; one finding per scan listing every match. First-party / vendored Alpine bundles are not flagged. Read-only filesystem walk; no network call.

### Added — PWA Studio check pack

- **`Check/PwaStudio/PwaStudioDetector`** ([#129](https://github.com/IronCartLabs/IronCartM2/issues/129)). Shared, DI-singleton detector composing the existing `ComposerLockReader` (looks for `magento/pwa` / `magento/module-pwa`), a `package.json` reader (looks for `@magento/pwa-studio` / `@magento/venia-ui` / `@magento/peregrine` / `@magento/venia-concept` in `dependencies` / `devDependencies` / `peerDependencies`), and a filesystem-marker probe (`pwa-studio.config.json`, `venia.config.json`, `packages/venia-concept/`). Any single signal flips the storefront into PWA mode for the IC-92x pack; the detection record is memoised so the three PWA-aware checks pay the lookup cost once.
- **IC-921 — GraphQL introspection enabled in production** ([#129](https://github.com/IronCartLabs/IronCartM2/issues/129)). Reads `graphql/validation/disable_introspection` via `ScopeConfigInterface` and `MAGE_MODE` via `State::getMode()`. Emits one MEDIUM finding when introspection is enabled (config `0` / unset) on a production-mode Magento install. Skipped silently on developer / default modes — introspection is desirable there.
- **IC-922 — GraphQL query depth / complexity limits** ([#129](https://github.com/IronCartLabs/IronCartM2/issues/129)). Reads `graphql/validation/maximum_query_depth` and `graphql/validation/maximum_query_complexity`. Emits one MEDIUM finding (listing every gap in the `evidence.gaps` array) when either knob is unset / non-numeric, ≤ 0, or above the safe ceilings (depth > 20, complexity > 300, aligned with Magento 2.4.7 shipping defaults).
- **IC-923 — GraphQL CORS allows wildcard origin** ([#129](https://github.com/IronCartLabs/IronCartM2/issues/129)). Reads `web/graphql/cors_allowed_origins` and flags the literal `*`, the literal `null` origin, and `*.<domain>` subdomain wildcards. Severity HIGH because PWA Studio's Apollo client routinely sends `Authorization: Bearer <customer-token>` headers — a wildcard origin lets any third-party site mount credentialed GraphQL requests from the visitor's browser. Skipped silently when the config is unset (Magento defaults to no CORS exposure).

### Added — Recon Phase 7 module-side checks

- **IC-073 / IC-074 — file-integrity baseline (Recon Phase 7.1)** ([IronCartLabs/IronCartWeb#1185](https://github.com/IronCartLabs/IronCartWeb/issues/1185), [#136](https://github.com/IronCartLabs/IronCartM2/pull/136)). New `Check/Integrity/FileHashCheck` diffs the live `app/code/**`, `app/etc/**`, and `vendor/magento/**` tree against a locally-built SHA-256 baseline at `var/recon/baseline.json`. Severity ladder: HIGH for `app/code/**` + `app/etc/**` drift, MEDIUM for `vendor/magento/**` drift, CRITICAL mass-tampering summary above 200 altered files. IC-074 LOW informational when no baseline exists yet. Pro-only: short-circuits to zero findings when `LicenseConfig::parsedClaims()` returns null, so free-tier installs see nothing from this check. New `bin/magento recon:integrity:rebaseline` CLI (gated by the new `IronCart_Scan::recon_integrity_rebaseline` ACL resource — distinct from `IronCart_Scan::run` so a scheduled-scan operator cannot silence the integrity check by re-baselining) regenerates the baseline; the command refuses to run without a verified Pro license so a compromised free-tier install cannot legitimise tampering. Bundled ignore whitelist at `etc/integrity-ignore.json` (prefixes `var/`, `generated/`, `pub/static/`, `pub/media/`, `.git/`; exact `app/etc/env.php`, `app/etc/config.php`). Read-only against the merchant filesystem; the only on-disk write is `var/recon/baseline.json`, touched exclusively by the rebaseline command. No outbound network calls.
- **IC-200..IC-205 — `Check/Integrity/EnvPhpPermissionsCheck` (Recon Phase 7.2)** ([IronCartLabs/IronCartWeb#1186](https://github.com/IronCartLabs/IronCartWeb/issues/1186), [#134](https://github.com/IronCartLabs/IronCartM2/pull/134)). Single check class emits up to six HIGH-severity findings from a Recon-grade `app/etc/env.php` sweep: file mode not `0640`-or-stricter (IC-200), owner is `root` or a known webserver user (IC-201), `env.php` is a symlink (IC-202), `crypt.key` matches a documented default value (IC-203), a `db.connection.*` entry has an empty password (IC-204), and `session.save = 'files'` with no explicit `save_path` (IC-205). Goes beyond the free-tier IC-030/IC-031/IC-032 by enforcing the stricter posture an outside-the-store scanner cannot observe — IC-030 only flags world-readable mode bits, IC-031 only flags the webserver-user owner case, and IC-032 only catches absent / string-placeholder crypt keys. Privacy invariant: never copies key bytes, password values, or session paths into the evidence payload — only structural facts (`present`, `default_match`, mode bits, owner name). Read-only; degrades with an `info` finding when env.php is missing or unreadable. `etc/di.xml` appends one new `IC-200` entry; the single class returns findings for all six IDs.
- **IC-014 — recent admin-actions audit (Recon Phase 7.3)** ([IronCartLabs/IronCartWeb#1187](https://github.com/IronCartLabs/IronCartWeb/issues/1187), [#133](https://github.com/IronCartLabs/IronCartM2/pull/133)). New `Check\AdminAudit\RecentActionsCheck` reads the last 24h of activity from `admin_user` (created / modified timestamps), `admin_passwords` (`last_updated`), and `admin_user_session` (login IPs + `updated_at`) and emits sub-findings for new admin users (`IC-014.new-admin`, HIGH), recently modified existing admin rows as a coarse role-change proxy (`IC-014.role-change`, MEDIUM), password resets (`IC-014.password-reset`, MEDIUM), the set of `/24` / `/48` login-IP prefixes (`IC-014.login-ips`, INFO), and logins outside an operator-configured business-hours window (`IC-014.off-hours`, HIGH). PII contract: usernames are SHA-256 hashed (first 16 hex chars) and IPs truncated to network prefixes by default; plaintext usernames only surface when the operator passes the existing `include-usernames` flag. Off-hours detection is suppressed until the operator sets `admin/security/business_hours_start` and `admin/security/business_hours_end` (24-hour ints) — default is "no opinion". Read-only: no raw SQL, no writes, no outbound network.

### Added — Recon push-event recipient (ironcart.dev side)

- **Module push events now have a server-side recipient.** The Recon Phase 7.4 ingest endpoint (`POST /api/recon/module-event`, [IronCartLabs/IronCartWeb#1188](https://github.com/IronCartLabs/IronCartWeb/issues/1188)) shipped on the ironcart.dev side this slot. The module does not yet emit push events from `1.4.0` — that producer ships in a follow-up minor release once the HMAC secret distribution path is finalised. Documented here so operators auditing the v6 / Recon-7 wave know the inbound side exists.

### Changed — CI

- **CI integration matrix extended with Hyvä + PWA Studio sandbox cells** ([#131](https://github.com/IronCartLabs/IronCartM2/issues/131), [#132](https://github.com/IronCartLabs/IronCartM2/pull/132)). Two new jobs in `.github/workflows/ci.yml` (`integration-hyva` and `integration-pwa`) boot the existing docker-compose Magento sandbox against the 2.4.7-p5 / PHP 8.3 baseline, layer in Hyvä-detection signals (composer `hyva-themes/magento2-theme-module` + a planted CDN-Alpine fixture template) and PWA-Studio-detection fixtures (a non-installed `package.json` + `pwa-studio.config.json` marker plus pre-configured GraphQL knobs), then drive new `tests/sandbox/hyva-integration.php` and `tests/sandbox/pwa-integration.php` drivers that assert IC-910..IC-913 and IC-921..IC-923 fire end-to-end against a real Magento boot. Gated on the same `INTEGRATION_ENABLED` repo variable as the default Luma `integration` cell. No `Check/` source touched.

### Changed

- **`etc/module.xml` `setup_version`** bumped from `1.3.0` to `1.4.0`. Read at runtime to construct the `IronCart-Scan/<version>` User-Agent on outbound HTTP surfaces.
- **`composer.json` `extra.module-version`** bumped from `1.3.0` to `1.4.0`. Kept in sync with `etc/module.xml`.
- **`etc/di.xml`** appends entries to the `CheckRegistry` `checks` argument across the v6 + Recon-7 wave: `IC-910`, `IC-911`, `IC-912`, `IC-913` (Hyvä); `IC-921`, `IC-922`, `IC-923` (PWA Studio); `IC-073` (Recon file-integrity, Pro-gated); `IC-200` (Recon env.php sweep, single class returns IC-200..IC-205); `IC-014` (Recon admin-actions audit). Declares `HyvaDetector` and `PwaStudioDetector` as `shared="true"`. Existing entries are unchanged — the wave is strictly additive.

### Notes

- Strictly additive — no removed or renamed CLI commands, class names, config keys, or DI bindings from the v1.3.0 baseline.
- Free OSS check pack stays open-source. The paywall axis (delivery + enrichment via the Recon subscription) is unchanged; IC-910..IC-913 + IC-921..IC-923 all ship under the MIT module like every other free-tier check. The Recon-specific checks (IC-073 file-integrity baseline, IC-200..IC-205 env.php sweep, IC-014 admin-actions audit) are present in the same MIT codebase but runtime-gated by the Ed25519 `LicenseConfig` parsed-claims check — free-tier installs see them silently no-op.
- No new outbound network calls from the module. The Hyvä / PWA / Recon checks are pure config / filesystem / DB reads; the Hyvä manifests (Checkout CSP hash + module min-version) ship in-repo and are refreshed on the OSV-snapshot cadence.
- Compat matrix unchanged: Magento 2.4.4–2.4.7 × PHP 8.1–8.3 stays green.
- Remediation guide stubs (`docs/checks/IC-014`, `docs/checks/IC-073`, `docs/checks/IC-200`..`IC-205`, `docs/checks/IC-910`..`IC-913`, `docs/checks/IC-921`..`IC-923`) land in IronCartWeb as a follow-up `agent:content` ticket once the check IDs are locked.
- Tracking epics: [IronCartLabs/IronCartWeb#884](https://github.com/IronCartLabs/IronCartWeb/issues/884) ("v6 — Hyvä/PWA Studio specific checks") and [IronCartLabs/IronCartWeb#186](https://github.com/IronCartLabs/IronCartWeb/issues/186) ("Recon Phase 7 — Optional Magento module").

### Install

```
composer require ironcartlabs/magento-scan:^1.4
bin/magento module:enable IronCart_Scan
bin/magento setup:upgrade
```

## [1.3.0] - 2026-05-18

The v5 module wave. Folds Pro entitlement plumbing, Adobe EQP-readiness
coverage, the deprecation-taxonomy revert (IC-060 + IC-070..073 stay in
Free OSS forever), a batch of admin-UI fixes, and the no-pivot copy
scrub into one tag. Strictly additive on top of `1.2.0` from the
merchant install perspective — no removed or renamed CLI / class /
config surface; upgrades are `composer update ironcartlabs/magento-scan
&& bin/magento setup:upgrade`.

### Added — Pro entitlement plumbing

- **`ironcart_scan/license/blob` admin config + Ed25519 verifier** ([#111](https://github.com/IronCartLabs/IronCartM2/pull/111), closes [#103](https://github.com/IronCartLabs/IronCartM2/issues/103)). New admin field under **Stores → Configuration → Ironcart → Scan** accepts an opaque license blob; the runtime verifier validates the Ed25519 signature against the bundled `ironcart.dev` public key and exposes the parsed entitlement (tier, expiry, store fingerprint) to the rest of the module. Free OSS continues to run identically when no blob is present — the check pack is unchanged regardless of tier.
- **Module-upgrade Pro callout after free-tier upload** ([#112](https://github.com/IronCartLabs/IronCartM2/pull/112), closes [#104](https://github.com/IronCartLabs/IronCartM2/issues/104)). After a successful free-tier upload, the CLI / admin surface renders a one-line callout pointing operators at the Recon subscription on `ironcart.dev/pricing`. Suppressed once a valid Pro entitlement is present.

### Added — Adobe EQP coverage

- **EQP gap audit for marketplace-mirror submission** ([#89](https://github.com/IronCartLabs/IronCartM2/pull/89), closes [#81](https://github.com/IronCartLabs/IronCartM2/issues/81)). New `docs/marketplace-eqp-audit.md` enumerates every Adobe EQP rule the module trips (or doesn't), with the per-item fix or documented seam. Re-walked on every release-readiness pass.
- **MEQP suppression of documented `ObjectManager::getInstance()` seams** ([#94](https://github.com/IronCartLabs/IronCartM2/pull/94), closes [#84](https://github.com/IronCartLabs/IronCartM2/issues/84)). Two intentional seams (factory-style ACL gate, schema-version probe) are now annotated with `@SuppressWarnings(PHPMD)` and matching MEQP suppression markers, so marketplace submission no longer flags them.
- **`i18n/en_US.csv` source locale** ([#95](https://github.com/IronCartLabs/IronCartM2/pull/95), closes [#86](https://github.com/IronCartLabs/IronCartM2/issues/86)). Source-locale translation file covering every `__()` call site and every `translate="…"` XML attribute in the module. Adobe Marketplace EQP's `MEQP2.Translation.MissingI18n` rule is a hard submission blocker without this. `bin/check-i18n.php` validator + new `i18n` CI job pin the invariant.
- **`RunScanNowButton` inline-JS refactor + `etc/csp_whitelist.xml`** ([#96](https://github.com/IronCartLabs/IronCartM2/pull/96), closes [#85](https://github.com/IronCartLabs/IronCartM2/issues/85)). The admin "Run scan now" button moves from an `on_click` inline-JS handler to a declarative `data-mage-init` attribute resolved by Magento's `mage/apply` bootstrap. New `etc/csp_whitelist.xml` declares the module's outbound `connect-src` host (`ironcart.dev`) so admins running `system/csp/mode_admin = restrict_mode` keep IC-060 / `--upload` / cron functionality. Zero inline JS emitted by the module.
- **i18n stubs for `de_DE`, `fr_FR`, `es_ES`, `nl_NL`** ([#113](https://github.com/IronCartLabs/IronCartM2/pull/113), closes [#108](https://github.com/IronCartLabs/IronCartM2/issues/108)). Machine-translated locale stubs across the four target languages; `MAGE_DEFAULT_LOCALE=de_DE` (etc.) flips CLI help text + admin grid copy to the active locale. JSON report stays locale-independent for downstream consumers.

### Reverted — Deprecation taxonomy (un-deprecate IC-060, IC-070..073)

- **Un-deprecate IC-060 + IC-070..073** ([#110](https://github.com/IronCartLabs/IronCartM2/pull/110), closes [#102](https://github.com/IronCartLabs/IronCartM2/issues/102), reverts [#90](https://github.com/IronCartLabs/IronCartM2/pull/90)). **IC-060, IC-070, IC-071, IC-072, IC-073 are NOT moving to a paid tier — disregard the v1.4.0 deprecation notice from PR #90.** All 43 checks remain in Free OSS. Pro (Recon subscription) gates delivery and enrichment, never check exclusivity. The deprecation registry (`Check/DeprecationRegistry.php`), admin-grid badge, `--include-deprecated` CLI flag, stderr `[DEPRECATED]` notices, and the `schema_version` `v0`→`v1` bump are all removed. The per-finding `deprecated_in` / `removal_in` / `replacement` / `migration_url` fields are gone; non-deprecated findings remain byte-identical to the v0 schema. Strategy context: [IronCartWeb#1071 amendment](https://github.com/IronCartLabs/IronCartWeb/issues/1071).
- **Remove marketplace-mirror fork artifacts** ([#109](https://github.com/IronCartLabs/IronCartM2/pull/109), closes [#101](https://github.com/IronCartLabs/IronCartM2/issues/101), reverts [#88](https://github.com/IronCartLabs/IronCartM2/pull/88)). Single-package strategy per the v5 amendment: one canonical `ironcartlabs/magento-scan` on Packagist, no sibling package. Drops `package-marketplace/`, `bin/build-marketplace.php`, the `build-marketplace` / `check-marketplace-version` / `clean-marketplace` Makefile targets, and the marketplace branch of `.github/workflows/release-marketplace.yml`. The workflow itself is retained — it now publishes only the OSS Packagist parity tarball on tag (and remains the natural home for a future canonical-source Marketplace tarball if Adobe Marketplace is ever pursued). Underlying technical driver: Packagist's one-package-per-VCS-URL rule.

### Fixed — Admin UI

- **Severity totals: restore per-severity identity in empty circles** ([#98](https://github.com/IronCartLabs/IronCartM2/pull/98), closes [#93](https://github.com/IronCartLabs/IronCartM2/issues/93)). Empty severity circles in the run-detail header no longer collapse to a single all-grey indicator — each severity keeps its own neutral color so operators can scan the row at a glance.
- **Scan detail: "Show all severities" toggle lifts the critical-only filter** ([#99](https://github.com/IronCartLabs/IronCartM2/pull/99), closes [#97](https://github.com/IronCartLabs/IronCartM2/issues/97)). _Superseded later in this release by #116 — see below._ Initial fix made the toggle actually clear the default-critical filter on the findings grid. The toggle is then removed entirely in #116 in favour of standard column filtering.
- **Run Scan Now: scans no longer stuck QUEUED when no queue consumer is running** ([#100](https://github.com/IronCartLabs/IronCartM2/pull/100), closes [#92](https://github.com/IronCartLabs/IronCartM2/issues/92)). The admin notice (severity MAJOR) now fires whenever an `ironcart_scan_run` row stays `queued` past the operator-tunable `ironcart_scan/runtime/consumer_alert_threshold_seconds` threshold (default 60s). Notice clears automatically when the queue drains. Detection-only — operators still need to wire up `bin/magento queue:consumers:start ironcartScanRunConsumer` or `cron_consumers_runner`; the README ["Running scans asynchronously"](README.md#running-scans-asynchronously) section documents both paths.
- **Scan detail grid: populate Detail column at persist time** ([#115](https://github.com/IronCartLabs/IronCartM2/pull/115), closes [#107](https://github.com/IronCartLabs/IronCartM2/issues/107)). `ScanRunConsumer::persistFinding()` now writes a flattened evidence + remediation-URL string into the `detail` column instead of `null`, so the run-detail grid renders something useful per row. `Report\FindingDetailFormatter` is a pure pipeline (no Magento types, unit-CI slice). Returns `null` when both evidence and remediation URL are empty so historical NULL rows keep rendering empty (no migration).
- **Scan detail grid: replace severity toggle with standard column filtering** ([#116](https://github.com/IronCartLabs/IronCartM2/pull/116), closes [#106](https://github.com/IronCartLabs/IronCartM2/issues/106)). Drops the bespoke "Show all severities" / "Show critical only" header button and lets admins narrow findings via the standard Magento severity column filter (`<filter>select</filter>` with `SeverityOptions`). Supports multi-select naturally (critical+high together). Deletes `ShowAllSeveritiesButton.php`, `ShowAllFlag.php`, the `SHOW_ALL_PARAM` plumbing in `ScanFindingDataProvider`, and the BackendSession dependency on `Controller\Adminhtml\Scans\View`. Default behaviour: fresh navigation shows every finding for the run.

### Changed — No-pivot copy scrub

- **README + composer.json description / keywords** ([#114](https://github.com/IronCartLabs/IronCartM2/pull/114), closes [IronCartWeb#1093](https://github.com/IronCartLabs/IronCartWeb/issues/1093) child). Rewrite README + `composer.json` so the module reads as a steady-state product, not an evolving roadmap. Strip all `v0 scaffolding` / `v2 pack` / `v3 adds` / `v4 adds` / "Later stages" framing. README "Security" section reframed as a description of the current outbound surface (not a chronology). Upload section aligned with the canonical story (3 free lifetime uploads + Recon subscription for monitoring). `composer.json` description replaced with a single steady-state sentence; topical keywords array added for Packagist discovery.

### Changed

- **`etc/module.xml` `setup_version`** bumped from `1.2.0` to `1.3.0`. Read at runtime to construct the `IronCart-Scan/<version>` User-Agent on outbound HTTP surfaces.
- **`composer.json` `extra.module-version`** bumped from `1.2.0` to `1.3.0`. Kept in sync with `etc/module.xml`.

### Notes

- No removed or renamed CLI commands, class names, config keys, or DI bindings _from the v1.2.0 baseline_. The deprecation taxonomy (`Check/DeprecationRegistry.php`, `--include-deprecated` flag, `schema_version` `v1`) shipped to `main` between v1.2.0 and v1.3.0 in PR #90 and was reverted in PR #110 before this tag — so installs upgrading from v1.2.0 → v1.3.0 see no exposure to the deprecation surface at all.
- Pro entitlement is a strictly additive surface in this release: the verifier reads `ironcart_scan/license/blob`, exposes the parsed entitlement, and powers the Pro callout in #112. Recon subscription delivery + enrichment surfaces (notification fan-out, fused external scan, team management) ship from the `ironcart.dev` SaaS side — the OSS module remains read-only and free.
- Tracking epic: [IronCartLabs/IronCartWeb#884](https://github.com/IronCartLabs/IronCartWeb/issues/884) (v5 module wave).

### Install

```
composer require ironcartlabs/magento-scan:^1.3
bin/magento module:enable IronCart_Scan
bin/magento setup:upgrade
```

## [1.2.0] - 2026-05-17

Continuous-monitoring minor release. Adds the v4 cron-driven loop on top
of the v3 opt-in `--upload` flow so merchants can keep ironcart.dev's
view of their store posture fresh without remembering to run the CLI by
hand. Strictly additive on top of `1.1.0` — no removed or renamed CLI /
class / config surface, so existing `composer require
ironcartlabs/magento-scan:^1.1` installs are forward-compatible.

### Added

- **Continuous-monitoring cron** ([#64](https://github.com/IronCartLabs/IronCartM2/issues/64)). New `Cron/UploadScan.php` handler, bound from `etc/crontab.xml` as job `ironcart_scan_upload_cron` under group `ironcart_scan`. Drives the same code path as `bin/magento ironcart:scan --upload`. Gated by `ironcart_scan/cron/enabled` (default `0` — hard "opt-in default OFF" invariant per #64), schedule controlled by `ironcart_scan/cron/schedule` (default `0 3 * * *` — daily at 03:00 store-server time). Token is the existing `ironcart_scan/upload/token` — no new credential surface. The merchant store controls when scans run; ironcart.dev never initiates a connection to the merchant store. Logging goes to a dedicated `var/log/ironcart_scan.log` channel separate from the system-wide cron log. Manual trigger: `bin/magento cron:run --group=ironcart_scan`.
- **Admin config: `Stores → Configuration → Ironcart → Scan → Continuous Monitoring`** ([#64](https://github.com/IronCartLabs/IronCartM2/issues/64)). New `cron` group under the existing `ironcart_scan` section in `etc/adminhtml/system.xml` with fields:
  - `Enable scheduled scan + upload` (Yes/No, default **No**) — `ironcart_scan/cron/enabled`.
  - `Schedule (crontab expression)` (text, default `0 3 * * *`) — `ironcart_scan/cron/schedule`. Re-read on every cron tick via `<config_path>` in `etc/crontab.xml`.
- **402 / free-tier exhausted handling** ([#64](https://github.com/IronCartLabs/IronCartM2/issues/64), depends on [IronCartWeb#1004](https://github.com/IronCartLabs/IronCartWeb/issues/1004)). New `UploadClientResult::CATEGORY_QUOTA_EXCEEDED` + `UploadRunnerOutcome::EXIT_QUOTA_EXCEEDED` (exit code `5`). When the ingest endpoint returns 402, the `CurlUploadClient` extracts the `upgrade_url` field from the JSON body (validated to be `https://`) and the runner / cron surface an "upgrade required" message including that URL. The cron schedule row goes `error` so the operator's standard cron-failure monitoring picks it up. The body is otherwise discarded — only the `view_url` field on a 2xx and the `upgrade_url` field on a 402 are ever rendered verbatim.

### Changed

- **`etc/module.xml` `setup_version`** bumped from `1.1.0` to `1.2.0`. Read at runtime to construct the `IronCart-Scan/<version>` User-Agent on outbound HTTP surfaces (IC-060 CVE proxy, IC-080..IC-085 CSP probe, `--upload`).
- **`composer.json` `extra.module-version`** bumped from `1.1.0` to `1.2.0`. Kept in sync with `etc/module.xml`.
- **`etc/di.xml`** wires the v4 cron handler with a virtual `IronCartScanCronLogger` channel pointed at `var/log/ironcart_scan.log`, so the upload outcome is tail-able independently of Magento's system-wide `var/log/cron.log`. The `UploadPayloadBuilder` / `UploadRunner` `moduleVersion` arguments are bumped to `1.2.0` to keep the User-Agent string aligned with the module version.

### Notes

- No removed / renamed CLI commands, class names, config keys, or DI bindings. Upgrade is `composer update ironcartlabs/magento-scan` + `bin/magento setup:upgrade`.
- The new cron is the first scheduled outbound surface in the module; it remains opt-in (off by default) per the v3+ design in the tracking epic. The merchant store accepts no inbound connections from ironcart.dev — the cron is a pull-from-store-and-push-outbound loop.
- Merchant-facing setup guide: <https://ironcart.dev/docs/scanner/continuous-monitoring>.
- Tracking epic: [IronCartLabs/IronCartWeb#884](https://github.com/IronCartLabs/IronCartWeb/issues/884) ("v4 — continuous monitoring").

### Install

```
composer require ironcartlabs/magento-scan:^1.2
bin/magento module:enable IronCart_Scan
bin/magento setup:upgrade
```

## [1.1.0] - 2026-05-17

First stable minor release. Graduates the package out of `-alpha` by folding in the v2 check packs (IC-050..IC-093) and the v3 opt-in upload flag. Strictly additive on top of `1.0.0-alpha.1` — no removed or renamed CLI / class / config surface, so existing `composer require ironcartlabs/magento-scan:^1.0@alpha` installs are forward-compatible. Merchants should move to `composer require ironcartlabs/magento-scan:^1.1`.

### Added

- **IC-050..IC-054 — code-smell pattern scan** ([#52](https://github.com/IronCartLabs/IronCartM2/pull/52)). New `Check/CodeSmell/` pack walks `app/code/` for `eval()`, `passthru`/`shell_exec`/`system`/`exec`, `unserialize` on untrusted input, dynamic `include`/`require`, and the `preg_replace` `/e` modifier. Each match is a separate finding with the offending file, line, and check ID.
- **IC-060 — OSV.dev CVE cross-reference** ([#55](https://github.com/IronCartLabs/IronCartM2/pull/55)). New `Check/Cve/` pack reads the installed composer package set and asks the `ironcart.dev/api/cve` proxy (read-only, no auth, no PII) for known CVEs against each `name@version`. Hardened cURL client mirrors the upload-flag posture: host-pinned, HTTPS-only, `FOLLOWLOCATION=0`. Module User-Agent identifies the module version from `etc/module.xml` `setup_version`.
- **IC-070/IC-071 — core file-integrity (Adobe `magento-core.json`)** ([#54](https://github.com/IronCartLabs/IronCartM2/pull/54)). Open-Source-only self-generated manifest under `etc/manifests/`; the runtime compares on-disk hashes against the bundled manifest for the detected Magento version and flags drift. Adobe Commerce is intentionally out of scope here (covered by Adobe's signed-release tooling).
- **IC-072 — composer-lock SHA1 integrity** ([#56](https://github.com/IronCartLabs/IronCartM2/pull/56)). Verifies that each installed package's distribution `shasum` in `composer.lock` matches the recorded SHA1 in the bundled `etc/manifests/composer-lock/<magento-version>.json`. Catches a tampered or replaced package post-install. The integration cells in `.github/workflows/ci.yml` now assert zero IC-072 HIGH findings on a clean sandbox install.
- **IC-080..IC-085 — CSP posture check pack** ([#53](https://github.com/IronCartLabs/IronCartM2/pull/53)). New `Check/Runtime/Csp/` pack probes the storefront for the presence and shape of a Content-Security-Policy header: missing CSP, `script-src` containing `'unsafe-inline'` / `'unsafe-eval'`, missing `frame-ancestors`, missing `report-uri` / `report-to`, `report-only` left on in production, and base-URL coverage. Loopback-host guard prevents probing private networks accidentally.
- **IC-090..IC-093 — webhook posture check pack** ([#51](https://github.com/IronCartLabs/IronCartM2/pull/51)). New `Check/Webhooks/` pack inspects Magento webhook subscriptions for plaintext (`http://`) destination URLs, private-network destinations (RFC1918 / loopback / link-local), missing signature secrets, and missing retry policy.
- **`bin/magento ironcart:scan --upload`** (v3, [#58](https://github.com/IronCartLabs/IronCartM2/pull/58)). Optional, opt-in HTTPS POST of the scan results to `https://ironcart.dev/api/scan/ingest`. Off by default. Hardened cURL client with host-pinning to `ironcart.dev`, `FOLLOWLOCATION=0`, HTTPS-only protocol set, and full TLS verification. Module-side payload size guards (500 findings / 1000 composer packages). Admin email and operator email are forbidden from the payload tree at every nesting depth; the module refuses to upload if either appears. Admin config exposed under **Stores → Configuration → Ironcart → Scan → Scan Upload**. See [docs/UPLOAD.md](docs/UPLOAD.md). First outbound-network surface in the module; remains opt-in per the v3+ design in the tracking epic.
- **README check-ID table rows for IC-070..IC-073** ([#61](https://github.com/IronCartLabs/IronCartM2/pull/61)). Documents the new file-integrity rows alongside the existing v0/v1 entries.

### Changed

- **CI sandbox docs / Makefile drift fixes** ([#41](https://github.com/IronCartLabs/IronCartM2/pull/41)). Realigned `make` targets and `docs/sandbox.md` with the current `markshust/docker-magento` layout. No runtime impact.
- **`etc/module.xml` `setup_version`** bumped from `0.2.0` to `1.1.0`. This value is read at runtime to construct the `IronCart-Scan/<version>` User-Agent on CSP probes (IC-080..IC-085), CVE proxy calls (IC-060), and `--upload` calls (v3).
- **`composer.json` `extra.module-version`** added with value `1.1.0` so the Composer manifest mirrors the Magento module manifest. Both sources are kept in sync on every minor / patch release.

### Notes

- No removed / renamed CLI commands, class names, config keys, or DI bindings. Upgrade is a `composer update ironcartlabs/magento-scan` + `bin/magento setup:upgrade`.
- All v2 check packs are read-only and offline; only the v3 `--upload` flag opens an outbound HTTP surface, and only when the merchant flips it on under Stores → Configuration → Ironcart → Scan → Scan Upload.
- Tracking epic: [IronCartLabs/IronCartWeb#884](https://github.com/IronCartLabs/IronCartWeb/issues/884) ("v2" + "v3 — module side").

### Install

```
composer require ironcartlabs/magento-scan:^1.1
bin/magento module:enable IronCart_Scan
bin/magento setup:upgrade
```

## [1.0.0-alpha.1] - 2026-05-16

First tagged alpha of the v1 admin-UI loop. Same read-only check pack as the untagged v0 baseline; the new surface area is the persistence + async + admin layer that exposes runs to merchants without dropping to the CLI.

### Added

- **DB schema.** New `db_schema.xml` tables:
  - `ironcart_scan_run` — one row per scan invocation (status, started/finished timestamps, trigger source, totals).
  - `ironcart_scan_finding` — per-check findings linked to a run (severity, check ID, target, message, payload JSON).
- **MessageQueue topic `ironcart.scan.run`.** DB-backed (`db` connection) consumer + publisher wired through `etc/queue.xml`, `etc/communication.xml`, and `etc/queue_consumer.xml`. CLI and admin both publish; the consumer persists results into the new tables.
- **Admin UI — listing.** `Ironcart > Security > Scan Runs` grid (UI component) with status, trigger, finding counts, started/finished columns, sortable + filterable.
- **Admin UI — detail.** Run-detail page showing the per-finding table grouped by severity, with the underlying check ID and payload for each row.
- **Admin UI — run-now button.** "Run scan" action publishes to `ironcart.scan.run`; the row appears immediately with `pending` status and the page polls until the consumer flips it to `completed` / `failed`.
- **ACL.** New `IronCart_Scan::scan_runs` resource gating the admin menu, listing, and run-now action.

### Unchanged

- **Check pack.** Same read-only checks as the pre-tag v0 baseline (admin-route hardening, dev-mode/secure-admin, exposed config files, known-vulnerable module versions). No new checks land in v1; the focus is the persistence + admin loop.
- **No outbound network calls.** Module remains read-only and offline by default per the v3+ opt-in design in the tracking epic.

### Install

```
composer require ironcartlabs/magento-scan:^1.0@alpha
bin/magento module:enable IronCart_Scan
bin/magento setup:upgrade
```

[Unreleased]: https://github.com/IronCartLabs/IronCartM2/compare/v1.7.0...HEAD
[1.7.0]: https://github.com/IronCartLabs/IronCartM2/compare/v1.6.3...v1.7.0
[1.6.3]: https://github.com/IronCartLabs/IronCartM2/compare/v1.6.2...v1.6.3
[1.6.2]: https://github.com/IronCartLabs/IronCartM2/compare/v1.6.1...v1.6.2
[1.6.1]: https://github.com/IronCartLabs/IronCartM2/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/IronCartLabs/IronCartM2/compare/v1.5.1...v1.6.0
[1.5.1]: https://github.com/IronCartLabs/IronCartM2/compare/v1.5.0...v1.5.1
[1.5.0]: https://github.com/IronCartLabs/IronCartM2/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/IronCartLabs/IronCartM2/releases/tag/v1.4.0
[1.3.0]: https://github.com/IronCartLabs/IronCartM2/releases/tag/v1.3.0
[1.2.0]: https://github.com/IronCartLabs/IronCartM2/releases/tag/v1.2.0
[1.1.0]: https://github.com/IronCartLabs/IronCartM2/releases/tag/v1.1.0
[1.0.0-alpha.1]: https://github.com/IronCartLabs/IronCartM2/releases/tag/v1.0.0-alpha.1
