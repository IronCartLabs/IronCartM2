# Recon sender

Optional and off by default. With a Recon connection key configured, the
module posts this store's Composer package list, Magento version and a
health event to [ironcart.dev](https://ironcart.dev), once a day from
Magento cron and on demand from the command line. Without a key it collects
nothing and opens no connection.

It is outbound only. ironcart.dev never connects to your store.

> Connection keys are not available on ironcart.dev yet. The sender is in
> the module so that it is there when they are.

This is separate from [`ironcart:scan --upload`](UPLOAD.md). The two have
their own settings and neither turns the other on. The Recon sender does not
run the scan checks and does not send findings.

## Turning it on

Entering a key is the opt-in. There is no second switch.

Either set the environment variable (it takes precedence):

```bash
export IRONCART_RECON_CONNECTION_KEY='icr1.<store id>.<secret>'
```

or use **Stores > Configuration > Ironcart > Scan > Recon Connection >
Connection key**, at default scope. Magento stores it encrypted, and the
module marks it as sensitive so that `app:config:dump` leaves it out of
`app/etc/config.php`.

To turn the sender off, clear the key. To stop a lost key from working,
revoke or rotate it on ironcart.dev as well.

If you use the environment variable, it must be set for the user and
process that run Magento cron, not only for your shell.

## Commands

```bash
bin/magento ironcart:recon:push --dry-run   # print what would be sent, send nothing
bin/magento ironcart:recon:push             # send it now
```

`--dry-run` prints the exact JSON body of each event, one per line. The
event ID and the time are new on every run. The key and the signature are
not part of the body and are never printed.

| Exit code | Meaning |
|---|---|
| `0` | Every event was delivered, or the dry run was printed |
| `1` | The push failed; the message says why |
| `2` | No connection key is configured |

The cron job `ironcart_scan_recon_push` runs daily at 04:20 in the
`ironcart_scan` cron group. It writes one line per run to
`var/log/ironcart_scan.log`. A failed push also marks its `cron_schedule`
row as `error`. Without a key the job returns at once and logs nothing.

## What is sent

Two events per push, in this order. If the first is not delivered, the
second is not sent.

**`magento_recon.modules.reported`**

| Field | Content |
|---|---|
| `eventType`, `eventId`, `timestamp` | Event name, a random ID, the time in UTC |
| `store.baseUrl` | The secure base URL at default scope |
| `store.baseUrls` | The https origins (`https://host[:port]`) of your websites, at most 50 |
| `store.magentoVersion` | For example `2.4.8-p2` |
| `store.magentoEdition` | `oss`, `commerce` or `unknown` |
| `modules[]` | One entry per package in `composer.lock`, development packages included |
| `modules[].name`, `modules[].composerPackage` | The Composer package name, in both fields |
| `modules[].version` | The installed version. For a branch install this is the branch name, for example `dev-main` |
| `modules[].enabled`, `modules[].source` | Always `true` and `composer`. It does not say whether the Magento module is enabled |

**`magento_recon.health.reported`**

| Field | Content |
|---|---|
| `eventType`, `eventId`, `timestamp` | As above |
| `store.baseUrl`, `store.baseUrls` | As above |
| `moduleVersion` | The installed version of this module |
| `status` | `ok` |

Package names include your private packages and any agency or client name in
them. Run the dry run first if that matters to you.

The request headers carry the store ID from your key, a signature, the time,
a random nonce and this module's version (`User-Agent`). As with any web
request, ironcart.dev sees the IP address your server connects from.

## What is not sent

- Admin accounts: no usernames, email addresses, names, or anything derived
  from them
- Customer or order data
- The connection key itself. Requests are signed with it
- Repository, `dist` or `source` URLs, checksums and credentials from
  `composer.lock` or `auth.json`
- Your admin URL. With **Use Custom Admin URL** on, Magento stores the admin
  domain as a base URL of the admin store. The sender does not read that
  store's settings
- Modules in `app/code` that are not Composer packages
- Scan findings, file contents, and anything from `app/etc/env.php`

## Limits

- **At most 1000 packages.** Above that, `magento/module-*`,
  `magento/framework*`, `magento/theme-*` and `magento/language-*` are left
  out. If more than 1000 remain, the push fails and nothing is sent.
- **Under 1 MiB per event.** Above that, the push fails and nothing is sent.
- **https only.** `web/secure/base_url` at default scope must be an
  `https://` URL.
- **Website scope.** `store.baseUrls` holds the base URL of each website. A
  domain set only on a single store view is not in the list.

## Results

The module decides by HTTP status and never prints or logs the response
body.

| Status | Message | What to do |
|---|---|---|
| 202 | accepted | |
| 200 | already received | Nothing. A retry reached the server twice |
| 401 | did not accept the connection key | Copy the key again, or check the server clock |
| 402 | no active Recon subscription | Check the subscription on ironcart.dev |
| 403 | paused or disabled in Recon | Resume the store on ironcart.dev |
| 409 | the store URL is not a base URL of this install | Compare the URL in Recon with the dry run |
| 400, 413, 422 | rejected the payload | [Open an issue](https://github.com/IronCartLabs/IronCartM2/issues) |
| 429 | too many requests | Wait for the number of seconds shown |
| 5xx, timeout | server error, timed out | Retried once after two seconds, then reported |

## Connection details

- HTTPS only, with certificate verification. No redirects, no cookies.
- The host must equal `ironcart_scan/recon/allowed_host` (default
  `ironcart.dev`), checked before a connection is opened. The endpoint is
  `ironcart_scan/recon/endpoint` (default
  `https://ironcart.dev/api/magento-recon/events`).
- 10 seconds to connect, 30 seconds in total. At most 64 KiB of response is
  read, and it is thrown away.
- Each request is signed in the `X-Ironcart-Module-Signature` header:
  `v1,store=<id>,t=<unix time>,nonce=<random>,sha256=<hex>`, where the digest
  is HMAC-SHA256 of `<store>.<t>.<nonce>.` followed by the body, keyed with
  the secret part of the connection key.
