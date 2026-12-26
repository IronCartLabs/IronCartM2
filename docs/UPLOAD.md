# `bin/magento ironcart:scan --upload`

Optional, opt-in hosted reporting. POSTs the scan output to
[ironcart.dev](https://ironcart.dev) so the operator (and any
collaborators on the same account) can view, share, and track scans
through a hosted dashboard.

**Off by default.** A fresh `composer require ironcartlabs/magento-scan`
install does not make any outbound calls; the scanner continues to run
read-only checks until the operator explicitly enables uploads in admin
config and passes the `--upload` flag.

## Enabling

1. Sign up at [ironcart.dev/scanner](https://ironcart.dev/scanner) — or
   claim an existing anonymous scan — and copy your token from the
   account dashboard.
2. In Magento admin: **Stores → Configuration → Ironcart → Scan → Scan Upload**.
3. Toggle **Enable scan upload to ironcart.dev** to `Yes`.
4. Paste your token into **ironcart.dev upload token** (stored encrypted
   via Magento's standard `Magento\Config\Model\Config\Backend\Encrypted`
   backend, same as `payment/*/private_key` and other operator secrets).
5. Save.

Then run:

```bash
bin/magento ironcart:scan --upload --format=json
```

On success, stdout includes the line:

```
Scan uploaded: https://ironcart.dev/scan/<id>
```

Releases v1.3.0 to v1.6.3 print `Scan uploaded (server returned no
view_url).` instead. The server did accept the upload; the module lost the
link ([#273](https://github.com/IronCartLabs/IronCartM2/issues/273)).

## What gets sent

The payload conforms to schema version `1` of the IronCartWeb ingest contract:

```json
{
  "schema_version": "1",
  "source": "ironcart-magento-scan/<module_version>",
  "store": {
    "base_url": "https://shop.example.com",
    "magento_version": "2.4.7-p3",
    "magento_edition": "community",
    "module_version": "<module_version>",
    "composer_packages": [
      {"name": "magento/product-community-edition", "version": "2.4.7-p3"}
    ]
  },
  "findings": [
    {
      "check_id": "IC-020",
      "severity": "critical",
      "title": "MAGE_MODE set to developer on non-localhost host",
      "evidence": {"mage_mode": "developer", "...": "..."},
      "remediation_url": "https://ironcart.dev/docs/checks/IC-020"
    }
  ]
}
```

Notes on the shape:

- `store.base_url` is normalised to lowercase host with no trailing
  slash. The server disambiguates uploads by `(account_id, base_url)`,
  so a stable canonical form is required.
- `store.base_url` is the storefront URL, never a custom admin URL
  (**Stores > Configuration > Advanced > Admin > Admin Base URL**). A
  scheduled upload always reads it for the default store view. So does a
  command-line upload, unless `MAGE_RUN_CODE` selects another store; then
  that store's URL is sent. Using both can give two store entries on
  ironcart.dev: see
  [Continuous monitoring](../README.md#continuous-monitoring-optional).
- `store.magento_edition` is lowercased — `community`, `enterprise`, or
  `cloud`.
- Findings preserve the v0 evidence shape but with the canonical key
  `check_id` (the in-module representation uses `id`).
- `source`, `store.module_version` and the `User-Agent` header carry the
  installed module version, read from `etc/module.xml`. Releases v1.2.0
  to v1.6.3 sent `1.2.0` here regardless of the installed version
  ([#243](https://github.com/IronCartLabs/IronCartM2/issues/243)).
- `license_blob` is added at the top level only when a Pro license is
  configured and verifies.
- `evidence` is whatever the check recorded, minus admin usernames
  and anything derived from them (next section). It can include file
  paths, config values and admin user IDs (IC-012). For the admin audit
  (IC-014) only counts and flags are sent. For IC-061, the names of
  packages the CVE lookup could not check stay in the local report and
  only their number is sent. The complete package list, those names
  included, is still sent as `store.composer_packages`.

The request also carries your upload token in the `Authorization`
header.

## No usernames, and no value derived from them, are uploaded

The module never sends an admin username to ironcart.dev, and never
sends a value made from one, such as a hash. There is no option that
turns this on and no exception list.

| Flags | Local report | Upload payload |
|---|---|---|
| `--upload` | no usernames; IC-014 lists truncated username hashes and login IP prefixes | no usernames, no hashes, no IP prefixes |
| `--include-usernames --upload` | usernames in IC-011 / IC-012 / IC-013 / IC-014 evidence, plus the above | the same: nothing username-derived |
| Scheduled scan (cron) | n/a | the same: nothing username-derived |

`--include-usernames` only decides whether usernames are recorded in
the local report. One class, `Check/Upload/UploadPiiGuard.php`, owns
the upload rules:

1. In every finding, the payload builder removes any evidence key
   whose name, ignoring case and punctuation, contains `username`, at
   any depth. That covers `username` and `usernames` (what the admin
   checks write), `username_hashes` (IC-014) and spellings such as
   `admin_username`, `user_name` or `usernameSha256`.
2. Findings of the admin audit (IC-014 and its sub-findings) keep only
   their numbers and booleans. Strings and lists are dropped whatever
   they are called, so a derived value cannot get through under a
   neutral key name.
3. The upload runner then checks the finished payload against both
   rules and refuses to send it if anything is left.

### What the admin audit (IC-014) uploads

| Sub-finding | Uploaded | Left on the store |
|---|---|---|
| `IC-014.new-admin` | `count` (admins created in the window), `lookback_seconds` | `username_hashes`, `usernames` |
| `IC-014.role-change` | `count` (existing admin rows modified), `lookback_seconds` | `username_hashes`, `usernames`, the `detection_method` text |
| `IC-014.password-reset` | `count`, `lookback_seconds` | `username_hashes`, `usernames` |
| `IC-014.login-ips` | `count` (distinct login IP prefixes), `lookback_seconds` | the `ip_prefixes` list, the `note` text |
| `IC-014.off-hours` | `count`, `lookback_seconds`, `business_hours_start`, `business_hours_end` | `username_hashes`, `usernames` |

Each finding's ID, severity, title (which states the count) and
remediation URL are uploaded as for every other check. What the hosted
side can no longer do with an IC-014 upload: tell whether the same
admin account, or the same login address, appears in two scans. The
module has no "new address" flag of its own, because it keeps no
history between scans.

IC-012 still uploads the numeric admin user IDs of accounts without
2FA. They are database keys, not derived from usernames.

When usernames were collected but not sent, the command prints `Admin
usernames were left out of the upload. They are in the local report
only.`

Releases v1.2.0 to v1.6.3 did send usernames when
`--include-usernames` and `--upload` were combined: the reject-list
named `admin_username`, but the checks write `username` and
`usernames`, so it never matched. From v1.4.0 they also sent IC-014's
truncated, unsalted SHA-256 username hashes and login IP prefixes with
every upload
([#243](https://github.com/IronCartLabs/IronCartM2/issues/243)).

## What is NEVER sent

- **Admin usernames, or anything derived from them.** See the section
  above.
- **Admin login IP addresses or prefixes.** IC-014 uploads how many
  distinct prefixes it saw, not the prefixes.
- **Admin email.** The module refuses to send any payload whose tree
  contains a key matching `admin_email`, `operator_email` or
  `admin_user_email`. The IronCartWeb ingest endpoint also rejects
  these keys with a 422 — defense in depth.
- **Customer or order PII.** No customer table, no order table, no
  email addresses outside the explicit reject-list. The findings come
  from the read-only check pack, which never touches customer / sales
  data.
- **Secrets from `app/etc/env.php`.** The composer package list comes
  from `composer.lock`, not from `env.php`. Crypt keys, database
  credentials, and queue passwords are never read in the upload path.
- **Cookies or sessions.** The upload client explicitly sets
  `CURLOPT_COOKIE=''` and is a server-to-server call. No browser state
  is carried.

## Hardened transport

The upload client (`Check/Upload/CurlUploadClient.php`) uses ext-curl
directly with the following defense-in-depth options:

| Option | Value | Rationale |
|---|---|---|
| `CURLOPT_FOLLOWLOCATION` | `false` | A 30x to a different host would defeat the host pin. |
| `CURLOPT_MAXREDIRS` | `0` | Belt-and-braces alongside the above. |
| `CURLOPT_PROTOCOLS` | `CURLPROTO_HTTPS` | No HTTP, FTP, file, gopher, dict. |
| `CURLOPT_REDIR_PROTOCOLS` | `CURLPROTO_HTTPS` | Same constraint for would-be redirects. |
| `CURLOPT_SSL_VERIFYPEER` | `true` | Public ironcart.dev — full TLS validation. |
| `CURLOPT_SSL_VERIFYHOST` | `2` | Match certificate against the requested hostname. |
| `CURLOPT_CONNECTTIMEOUT` | `10` | Fail fast if the endpoint is unreachable. |
| `CURLOPT_TIMEOUT` | `60` | Total budget; uploads can be slower than the CVE proxy. |
| `CURLOPT_COOKIE` | `''` | Anonymous server-to-server context. |

In addition, before any socket is opened, the destination URL is parsed
in pure PHP and the host is matched (case-insensitively) against the
`Allowed Host` admin config (default `ironcart.dev`). A misconfigured
endpoint never reaches DNS resolution.

## Size guards

The module short-circuits with a clear "payload would exceed server
limit" message before any socket is opened if either:

- `findings.length > 500`, or
- `composer_packages.length > 1000`.

These bounds mirror the IronCartWeb ingest endpoint's 413 cutoffs.

## Retry policy

- **4xx responses** are NOT retried — they are configuration errors
  (bad token, payload too large, schema mismatch) and retrying just
  spams the server.
- **5xx responses** and **transport timeouts** are retried exactly
  once, with a 2-second backoff.
- After the retry, the command exits non-zero with a stable category
  label on stderr (`auth`, `payload_too_large`, `server`, `timeout`,
  `transport`). The server's response body is NEVER echoed verbatim,
  so a misconfigured IronCartWeb instance cannot accidentally surface
  internal error messages to the operator's terminal.

## Exit codes

| Code | Meaning |
|---|---|
| `0` | Upload succeeded, or upload was correctly skipped because `ironcart_scan/upload/enabled = 0`. |
| `2` | Misconfigured: token missing, payload size guard tripped, host pin rejected the URL, or server returned 401 / 403 / 413. Cron picks this up. |
| `3` | Transport failure: timeout, DNS, TLS, or libcurl error. Try again later or check outbound connectivity. |
| `4` | Server failure: 5xx after retry, or 400 / 422 (schema mismatch — update the module). |

The scan results are still emitted on stdout regardless of the upload
outcome — `--upload` does not gate or modify the scan report itself.

## Advanced: overriding the endpoint (staging / QA)

The Magento admin UI hides the `Endpoint URL` and `Allowed host` fields
unless `Enable scan upload to ironcart.dev` is `Yes`. To run against a
local Next.js dev server (e.g. for testing the IronCartWeb ingest
endpoint before promotion), set both via the CLI:

```bash
bin/magento config:set ironcart_scan/upload/endpoint     "http://127.0.0.1:3000/api/scan/ingest"
bin/magento config:set ironcart_scan/upload/allowed_host "127.0.0.1"
bin/magento config:set ironcart_scan/upload/enabled      1
```

The upload client respects whatever `allowed_host` is configured —
**you cannot trick the production module into uploading to an arbitrary
host without also setting `allowed_host` to match**. This is the
defense-in-depth guard against a runtime admin-config tamper.

To go back to production:

```bash
bin/magento config:set ironcart_scan/upload/endpoint     "https://ironcart.dev/api/scan/ingest"
bin/magento config:set ironcart_scan/upload/allowed_host "ironcart.dev"
```

## Multi-store agency configuration (env vars + CLI overrides)

Agencies running one Composer install per client face friction with the
admin UI paste flow: 30 stores means 30 logins and 30 manual token /
license-blob paste operations. The `--upload` pipeline supports two
alternate delivery paths for the same values; the original admin UI
paste flow is unchanged and backward compatible.

### Resolution order

For each of the three multi-store-friendly settings, the module
resolves the live value in this order, highest precedence first:

| Setting | Layer 1 (CLI override) | Layer 2 (env var) | Layer 3 (admin config) |
|---|---|---|---|
| License blob | `--license=<blob>` | `IRONCART_SCAN_LICENSE_BLOB` | `ironcart_scan/license/blob` (encrypted) |
| Upload token | `--upload-token=<token>` | `IRONCART_SCAN_UPLOAD_TOKEN` | `ironcart_scan/upload/token` (encrypted) |
| Upload enabled flag | _(none — opt-in must come from env or admin)_ | `IRONCART_SCAN_UPLOAD_ENABLED` | `ironcart_scan/upload/enabled` |

Within Layer 3, Magento's standard scope resolution applies — a value
saved at the **per-website** scope wins over the **default** scope.
Per-store scope wins over per-website. This is the existing admin-UI
paste flow and is unchanged.

Layers 1 and 2 are global to the running PHP process; they are not
website- or store-scoped. An agency that needs per-store distinction
between bundled and separate Composer installs should either:

- Wrap each `bin/magento ironcart:scan --upload` invocation in a small
  shell script that exports the appropriate `IRONCART_SCAN_*` values
  for that store before invoking the CLI, **or**
- Pass `--license=` / `--upload-token=` explicitly per invocation.

Both Layer 1 and Layer 2 values are treated as plaintext — they are
NOT routed through `Magento\Framework\Encryption\Encryptor`. Only
Layer 3 admin-config values are encrypted at rest, because the admin
backend stores them via the standard `Encrypted` backend model.

### CLI override examples

One-shot CI / cron-driven run (no admin paste, no env file):

```bash
bin/magento ironcart:scan --upload \
  --license="$(cat /etc/ironcart/license.blob)" \
  --upload-token="$(cat /etc/ironcart/upload.token)" \
  --format=json
```

The CLI override is one-shot — it does not write to `core_config_data`,
so the next admin-UI scan still uses whatever the admin or env layer
provides.

### Env-var examples

For Magento Cloud / Docker / Kubernetes deploys where env injection is
idiomatic and admin UI paste is impractical:

```bash
export IRONCART_SCAN_LICENSE_BLOB="<base64url-json>.<base64url-sig>"
export IRONCART_SCAN_UPLOAD_TOKEN="ic_live_xxxxxxxxxxxxxxxx"
export IRONCART_SCAN_UPLOAD_ENABLED=1

bin/magento ironcart:scan --upload --format=json
```

Truthy values for `IRONCART_SCAN_UPLOAD_ENABLED` are (case-insensitive):
`1`, `true`, `yes`, `on`. Falsy values are `0`, `false`, `no`, `off`.
Any other value (or an exported-but-empty `=`) falls through to the
admin flag at `ironcart_scan/upload/enabled`.

### Verification posture is unchanged

Whichever layer wins, the license blob is run through the same
`LicenseVerifier` (Ed25519, compiled-in public key, 60-second clock
skew). There is no "less-strict-because-it-came-from-CLI" mode. A
malformed or expired CLI / env blob fails verification exactly like a
malformed admin-config one — the upload payload simply omits the
`license_blob` field and the operator sees the existing free-tier
upgrade nag.

## Settings dumps and `config.php`

The module marks the upload token, the license blob and the Recon connection
key as sensitive. `bin/magento app:config:dump` therefore leaves them out of
`app/etc/config.php`, the file most stores commit to Git. Magento writes the
values from the database to `app/etc/env.php` on the server where you run the
dump, still encrypted.

After a dump, Magento suggests `CONFIG__DEFAULT__...` environment variables
for sensitive settings. Do not put a plain token or license there: the module
expects an encrypted value in those. Use `IRONCART_SCAN_UPLOAD_TOKEN`,
`IRONCART_SCAN_LICENSE_BLOB` and `IRONCART_RECON_CONNECTION_KEY` instead.

### Removing a token or license that is already in `config.php`

Releases up to 1.7.0 did not mark the token and the license as sensitive, so
a dump wrote both to `config.php`, encrypted with the store's key. They keep
working after the upgrade, and they stay in the file until you remove them:

1. First set the values outside `config.php`, on the server where you run the
   dump and on every server that gets the file from your repository. Either
   use the environment variables above, or store them in that server's
   `env.php`, which wins over `config.php`:

   ```bash
   bin/magento config:set --lock-env ironcart_scan/upload/token '<token>'
   bin/magento config:set --lock-env ironcart_scan/license/blob '<license blob>'
   ```

   **Do not skip this.** The next dump removes the values from `config.php`
   and does not copy them anywhere. A server without the values elsewhere then
   uses those in its own database, which can be older. If there are none,
   uploads stop or go out without the license.
2. Run `bin/magento app:config:dump` again and commit the new `config.php`.
3. If anyone else could read the file, replace the token and the license. The
   old values stay in the Git history.

## Disabling

Set `ironcart_scan/upload/enabled` to `No` in admin. The next
`--upload` invocation prints `Upload disabled (admin → ...). Skipping.`
and exits 0 without opening any socket. If the continuous-monitoring
cron is still enabled, each run logs a warning to
`var/log/ironcart_scan.log` that the scan ran and the upload was
skipped.

To remove the token entirely:

```bash
bin/magento config:set ironcart_scan/upload/token ''
```

## Schema versioning

This is `schema_version = "1"`. Bumping the schema version requires
coordinated changes on both the module and the IronCartWeb ingest
endpoint; mismatched versions are rejected server-side with a 422 and
the operator-facing message "schema version mismatch — update the
ironcartlabs/magento-scan module".

## Related issues

- [IronCartLabs/IronCartM2#57](https://github.com/IronCartLabs/IronCartM2/issues/57) — module-side `--upload` flag (this doc)
- [IronCartLabs/IronCartWeb#984](https://github.com/IronCartLabs/IronCartWeb/issues/984) — IronCartWeb `/api/scan/ingest` endpoint
- [IronCartLabs/IronCartWeb#982](https://github.com/IronCartLabs/IronCartWeb/issues/982) — v3 scope decisions
- [IronCartLabs/IronCartWeb#884](https://github.com/IronCartLabs/IronCartWeb/issues/884) — tracking epic
