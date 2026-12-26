# `data/` — bundled scanner inputs

This directory ships read-only reference data the scanner needs at runtime.
Files here are loaded directly from disk; v0 makes **no outbound network
calls**, and that invariant is enforced by code review.

## Files

### `osv-magento.json`

A curated snapshot of [OSV.dev](https://osv.dev/) advisories that affect
Magento Open Source / Adobe Commerce or the Packagist packages typically
installed alongside it. IC-002 (`Check\PatchLevel\ComposerAdvisoryCheck`)
parses `composer.lock` and cross-references each installed package
against this file.

The snapshot must stay **≤ 500 KB on disk** (issue
[#3](https://github.com/IronCartLabs/IronCartM2/issues/3) constraint).
Strip OSV fields that are not consumed by the scanner — keep only `id`,
`aliases`, `summary`, `published`, `severity`, `package`, `affected`
ranges, and `reference`.

**Schema** (`schema_version: "v0"`):

```json
{
  "schema_version": "v0",
  "generated_at": "YYYY-MM-DD",
  "source": "https://osv.dev/",
  "ecosystem": "Packagist",
  "advisories": [
    {
      "id": "GHSA-...",
      "aliases": ["CVE-..."],
      "summary": "...",
      "published": "YYYY-MM-DD",
      "severity": "critical|high|medium|low",
      "package": "vendor/name",
      "affected": [
        {"introduced": "0", "fixed": "1.2.3"}
      ],
      "reference": "https://..."
    }
  ]
}
```

**Vendor-bulletin entries.** When Adobe fixes a Composer package and OSV
has no advisory for it, the snapshot may carry an entry taken from the
Adobe bulletin instead. These entries follow the same schema and are
identified by an `id` that is the bulletin ID (`APSB26-237`) and a
`reference` that is the bulletin URL. There is one entry per package.

- `severity` is the bulletin's rating. IC-002 still raises the reported
  severity with the age of the advisory, as it does for every entry.
- `aliases` lists only CVEs the bulletin assigns to that package. When
  Adobe does not say which CVE affects which package, leave it empty and
  name the CVEs in `summary`, with a statement that the mapping is not
  published. Put exploit preconditions in `summary` too.
- When the bulletin leaves a gap between the last affected and the fixed
  version, set both `last_affected` and `fixed` on the range. IC-002 then
  reports only versions the bulletin calls affected and still shows the
  fixed version. Example: `magento/services-id` is affected up to 3.3.5
  and fixed in 3.3.7, and Adobe says nothing about 3.3.6.
- They are temporary. Once OSV publishes an advisory for the same package
  and any CVE named in the entry, the OSV record replaces it (refresh
  step 4), so a package is never reported twice for one CVE.

### `MagentoPatchCatalog.php` (in `Check/PatchLevel/`)

The same v0 bundling rule applies to the in-code patch catalogue used by
IC-001. Refresh both at the same time so reported "days behind latest"
numbers stay consistent.

## Manual refresh procedure (v0)

Automation lands in v2 (tracked in the `agent:ops` queue). Until then,
maintainers refresh the snapshot by hand:

1. **Pull the Packagist ecosystem dump** from
   [https://osv-vulnerabilities.storage.googleapis.com/Packagist/all.zip](https://osv-vulnerabilities.storage.googleapis.com/Packagist/all.zip)
   and extract it locally. (You can `curl` it from your dev box — the
   scanner itself must not.)
2. **Filter to Magento-relevant packages.** A practical seed list:
   - `magento/product-community-edition`
   - `magento/product-enterprise-edition`
   - `magento/framework`
   - `magento/module-*`
   - the top-100 transitive deps shown by
     `composer show --tree` on a stock 2.4.7 install (Symfony, Guzzle,
     Laminas, Monolog, Smarty, TinyMCE, CKEditor, Dompdf, phpseclib, …).
   The 2026-10-21 refresh used every package in `magento/magento2`'s own
   `composer.lock` (`packages` + `packages-dev`) at the newest tag of each
   supported line (`2.4.7-p10`, `2.4.8-p5`, `2.4.9`) as the third-party
   seed list.
3. **Reshape each OSV record** to the schema above. Map OSV's
   `database_specific.severity` (or `severity[].score`) to the
   `critical|high|medium|low` vocabulary used by
   [`Report\Severity`](../Report/Severity.php). Skip withdrawn records.
   Turn each OSV `events` sequence into `{introduced, fixed}` /
   `{introduced, last_affected}` pairs. Turn a `versions`-only entry into
   one `{introduced: v, last_affected: v}` pair per version.

   Magento core needs three extra rules. Without them IC-002 either misses
   core advisories or flags fully patched stores:

   - **Remap `magento/community-edition` → `magento/product-community-edition`.**
     GHSA files core advisories under the `magento/magento2` root package
     name, which never appears in a merchant `composer.lock`. The
     metapackage uses the same version numbers.
   - **Clip ranges to one release line.** GHSA ranges often span lines
     (e.g. `introduced 0, fixed 2.4.5-p14`). `version_compare()` orders
     every `2.4.4-pN` below `2.4.5`, so an unclipped range flags a fully
     patched 2.4.4 store. Clip each range to the line of its upper bound.
     For each older line (≥ 2.4.4) that the range covered and that has no
     range of its own, add a range ending at the release Adobe shipped
     for that line in the same patch cycle. Same-cycle peers come from the
     [Released versions](https://experienceleague.adobe.com/en/docs/commerce-operations/release/versions)
     page. Drop ranges that end before 2.4.4.
   - **Keep every version an advisory lists**, including a bare
     single-version entry above the end of a range on the same line. GHSA
     writes an affected release that way: CVE-2026-48356 has a range ending
     at `2.4.9-beta1` plus a separate `2.4.9`, and 2.4.9 is affected. Drop
     a listed version, or a whole advisory, only when it is in the table
     below. To add a row, read the Adobe bulletin, confirm the reason, and
     link the source.

   **Reviewed exceptions** (the only versions or advisories to drop):

   | Advisory | Drop | Reason | Source (checked) |
   |---|---|---|---|
   | GHSA-8jxc-5f94-22vh (CVE-2023-26366), GHSA-9mx6-4gg4-85xj (CVE-2023-26367), GHSA-rq36-9f5f-2gw7 (CVE-2023-38249), GHSA-h3g9-cwr6-hphx (CVE-2023-38250), GHSA-7pfc-834q-h497 (CVE-2023-38251) | the bare `2.4.7` | Adobe lists `2.4.7-beta1` and earlier as affected and `2.4.7-beta2` as fixed, so the 2.4.7 release has the fix | [APSB23-50](https://helpx.adobe.com/security/products/magento/apsb23-50.html) (2026-12-26) |
   | GHSA-p3ch-8535-fp8j (CVE-2026-48356) | the whole advisory | Fixed only by an isolated patch file, which does not change the version. IC-004 reads the files and reports the CVE; an entry here would also flag patched stores | [APSB26-73](https://www.adobe.com/trust/security/products/commerce/apsb26-73.html) (2026-12-26) |
   | GHSA-fj37-xm58-mf28 (CVE-2026-75650) | the whole advisory | As above, reported by IC-003 | [Adobe KB for APSB26-146](https://experienceleague.adobe.com/en/docs/commerce-knowledge-base/kb/announcements/commerce-apsb26-146) (2026-12-26) |

   Sanity check: run the latest release on every supported line against the
   new snapshot and list the `magento/product-community-edition` matches. A
   match is correct when the Adobe bulletin lists that release as affected.
   Check each one against its bulletin. Never remove a match only to make
   the list empty.

   Fixes that Adobe ships only as **isolated security patch files** (no
   `-pN` release) have no `fixed` Composer version. An entry here reports
   every store on the version, patched or not. When such an advisory
   appears in OSV, either keep it, or add a file-signature check like
   IC-003 / IC-004 / IC-005 and list the advisory as an exception above. Do not
   drop it without a check that reports it.
4. **Carry over or replace vendor-bulletin entries** (`id` starting with
   `APSB`; see above). They are not in the OSV dump, so copy them from the
   current snapshot. Drop an entry when the new OSV data has an advisory
   for the same package and any CVE named in the entry, and update the
   unit test that covers it.
5. **Sort by package then by `id`** so diffs are reviewable, and write
   the result to `data/osv-magento.json`.
6. **Bump `generated_at`** to today's date (UTC). It records the last OSV
   refresh, so leave it alone when only adding a vendor-bulletin entry.
7. **Refresh `MagentoPatchCatalog::RELEASES`** from the Adobe Commerce
   [Released versions](https://experienceleague.adobe.com/en/docs/commerce-operations/release/versions)
   page so IC-001 keeps grading severity correctly. Catalogue only Composer
   versions (`X.Y.Z` / `X.Y.Z-pN`). Never add isolated-patch labels such as
   `2.4.9-2026-sep`: a unit test enforces the key format.

   **Every month, on Patch Tuesday:** when Adobe publishes a Commerce
   bulletin that ships monthly isolated security patches, append one row
   to `MagentoPatchCatalog::ISOLATED_PATCHES`. Take `released` from the
   bulletin's "Date published", `label` from its `-YYYY-mon` suffix, and
   `commerce` / `open_source` from the lines in its Adobe Commerce and
   Magento Open Source Solution tables. Bulletin pages live at
   `https://www.adobe.com/trust/security/products/commerce/<id>.html`.
   IC-001 uses this list only as an evidence hint and never as a version.
   Skip out-of-band hotfixes such as APSB26-146; file-signature checks
   cover those. When the next `-pN` ships, older rows stop hinting
   automatically, because they predate it.
8. **Verify size**:

   ```bash
   wc -c data/osv-magento.json   # must be <= 512000
   ```

9. **Run the unit tests**:

   ```bash
   composer test
   ```

10. **Open a PR labelled `agent:dev`**.

If the snapshot ever exceeds 500 KB, trim packages outside the
"installed on a stock 2.4.x merchant" set rather than dropping advisory
fields; reviewers rely on `summary` and `reference` to validate each
finding.
