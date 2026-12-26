<?php

/**
 * IronCart_Scan — IC-060 OSV.dev cross-reference via the ironcart.dev proxy.
 *
 * Collects the installed package list from `composer.lock`, POSTs it to
 * `https://ironcart.dev/api/cve` (the proxied branch of the v2 OSV
 * decision — see `.claude/memory/project_open_decisions.md`, locked
 * 2026-05-16), and emits one finding per package with a known advisory.
 *
 * Module side stays read-only-from-store-perspective: outbound network
 * is gated behind a single explicit POST whose destination is checked
 * against an `ironcart.dev` allowlist *before* any socket is opened
 * ({@see CveProxyClient}). The merchant must opt in via the
 * `ironcart_scan/cve/enabled` admin config flag; default is OFF, and
 * when disabled this check returns ONE info-level finding telling the
 * operator where to flip the switch.
 *
 * Failure mode: any error (host-check refusal, curl transport, non-2xx,
 * JSON parse) emits ONE informational IC-061 finding ("OSV cross-
 * reference unavailable") and returns — the rest of the scan continues.
 * A 200 from the proxy is always complete; when it could not look up every
 * package it answers 503 (IronCartWeb#1716). Packages this check cannot send
 * and rows it cannot read add an IC-061 "incomplete" finding, so a partial
 * result never looks clean.
 *
 * Severity is computed from the CVSS v3 base score the proxy returns:
 *
 *   - CRITICAL when score >= 9.0
 *   - HIGH     when 7.0 <= score < 9.0
 *   - MEDIUM   when 4.0 <= score < 7.0
 *   - LOW      when 0   <= score < 4.0
 *
 * Payload contains zero PII. Package names and versions only — no
 * domain, admin username, IP, or store identifier. The proxy logs the
 * source IP from the HTTP request itself; nothing else is sent.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\Cve;

use IronCart\Scan\Check\CheckInterface;
use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\ModuleListInterface;
use Throwable;

/**
 * IC-060 — Composer package CVE cross-reference via ironcart.dev proxy.
 */
class ComposerCveCheck implements CheckInterface
{
    public const ID = 'IC-060';

    public const FALLBACK_ID = 'IC-061';

    /**
     * Admin config path for the opt-in flag. Defaults to `0`
     * (disabled) via `etc/config.xml`. Operators flip it in
     * Stores → Configuration → Ironcart → Scan → Enable CVE lookup.
     */
    public const CONFIG_ENABLED = 'ironcart_scan/cve/enabled';

    /**
     * Proxy endpoint. Hard-coded — the {@see CveProxyClient::ALLOWED_HOST}
     * allowlist already pins the host, but pinning the full URL here as
     * well means a configuration mistake can't even point at a different
     * path on the right host.
     */
    public const PROXY_URL = 'https://ironcart.dev/api/cve';

    public const REMEDIATION_URL_BASE = 'https://ironcart.dev/docs/checks/IC-060';

    private const FALLBACK_REMEDIATION_URL = 'https://ironcart.dev/docs/checks/IC-061';

    private const SCHEMA_VERSION = '1';

    /**
     * Single-call cap. Magento 2.4 base install has ~250 composer
     * packages; merchants who add a handful of extensions still fit
     * comfortably here. Beyond this we batch.
     */
    public const BATCH_THRESHOLD = 500;

    /**
     * Chunk size for the batched path.
     */
    public const BATCH_SIZE = 200;

    private const MODULE_NAME = 'IronCart_Scan';

    /**
     * Versions the proxy accepts.
     */
    private const VERSION_PATTERN = '/^[A-Za-z0-9._+-]{1,64}$/D';

    /**
     * A package installed from a branch: `dev-main`, `dev-feature/x`,
     * `2.4.x-dev`. Advisories are listed by release version, so a branch
     * would match the wrong ones and is not looked up.
     */
    private const BRANCH_PATTERN = '/^dev-|-dev$/Di';

    private const ADVISORY_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D';

    private const REMEDIATION_URL_PATTERN = '~^https://ironcart\.dev/[A-Za-z0-9._/?&=%#:-]{0,500}$~D';

    private const MAX_SUMMARY_LENGTH = 500;

    /**
     * How many unchecked packages the IC-061 evidence names. The count is
     * always complete.
     */
    private const MAX_NAMED_PACKAGES = 20;

    /**
     * Severity thresholds keyed by lower-bound CVSS v3 base score.
     * Ordered worst-first.
     *
     * @var list<array{0: float, 1: string}>
     */
    private const SEVERITY_THRESHOLDS = [
        [9.0, Severity::CRITICAL],
        [7.0, Severity::HIGH],
        [4.0, Severity::MEDIUM],
        [0.0, Severity::LOW],
    ];

    public function __construct(
        private readonly ComposerLockReader $lockReader,
        private readonly CveProxyClient $proxyClient,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ModuleListInterface $moduleList
    ) {
    }

    /**
     * @inheritDoc
     */
    public function run(): array
    {
        if (!$this->isEnabled()) {
            return [[
                'id' => self::ID,
                'title' => 'OSV cross-reference disabled (opt-in)',
                'severity' => Severity::INFO,
                'evidence' => [
                    'status' => 'disabled',
                    'config_path' => self::CONFIG_ENABLED,
                    'enable_via' => 'Stores → Configuration → Ironcart → Scan → Enable CVE lookup',
                ],
                'remediation_url' => self::REMEDIATION_URL_BASE,
            ]];
        }

        try {
            $packages = $this->lockReader->packages();
        } catch (Throwable $e) {
            return [$this->fallbackFinding('composer.lock unavailable: ' . $e->getMessage())];
        }

        if ($packages === []) {
            return [];
        }

        $accepted = array_filter(
            $packages,
            static fn (string $version): bool => self::matches(self::VERSION_PATTERN, $version)
                && !self::matches(self::BRANCH_PATTERN, $version)
        );
        $leftOut = array_diff_key($packages, $accepted);
        $unreadable = 0;

        $userAgent = $this->userAgent();
        $findings = [];

        foreach ($accepted === [] ? [] : $this->chunkPackages($accepted) as $batch) {
            $payload = [
                'schema_version' => self::SCHEMA_VERSION,
                'source' => sprintf('ironcart-magento-scan/%s', $this->moduleVersion()),
                'packages' => $batch,
            ];

            $response = $this->proxyClient->post(self::PROXY_URL, $payload, $userAgent);

            if ($response === null) {
                // Any single-batch failure is total — emit one IC-061
                // and stop calling out. We don't want a half-populated
                // report that looks complete but silently dropped the
                // remaining batches.
                return [$this->fallbackFinding('proxy request failed')];
            }

            $rawFindings = $response['findings'] ?? null;
            if (!is_array($rawFindings) || !array_is_list($rawFindings)) {
                return [$this->fallbackFinding('unexpected response shape (no findings array)')];
            }

            // The proxy answers with lower-case package names.
            $sent = [];
            foreach ($batch as $package) {
                $sent[strtolower($package['name'])] = $package;
            }

            foreach ($rawFindings as $raw) {
                $finding = $this->normaliseFinding($raw, $sent);
                if ($finding !== null) {
                    $findings[] = $finding;
                } else {
                    $unreadable++;
                }
            }
        }

        if ($leftOut !== [] || $unreadable > 0) {
            $findings[] = $this->incompleteFinding($leftOut, $unreadable);
        }

        return $findings;
    }

    /**
     * Read the opt-in flag. Defaults to disabled — see `etc/config.xml`.
     */
    private function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::CONFIG_ENABLED);
    }

    /**
     * Slice the package map into POST-ready chunks.
     *
     * Stores at most 500 packages in a single request; beyond that we
     * batch in chunks of 200 so the request stays well below any
     * reasonable WAF body-size limit.
     *
     * @param array<string, string> $packages name → version map.
     *
     * @return list<list<array{name:string, version:string}>>
     */
    private function chunkPackages(array $packages): array
    {
        $flat = [];
        foreach ($packages as $name => $version) {
            // The proxy lower-cases names and refuses a request that
            // holds one package in two versions.
            $flat[strtolower((string) $name)] = ['name' => $name, 'version' => $version];
        }

        if (count($flat) <= self::BATCH_THRESHOLD) {
            return [array_values($flat)];
        }

        return array_chunk($flat, self::BATCH_SIZE);
    }

    /**
     * Coerce one proxy `findings[]` row into the canonical v0 finding
     * shape. Returns null for a row that names no package we sent or no
     * usable advisory ID; the caller counts those and reports them.
     *
     * The advisory text comes from third parties and ends up in a
     * terminal, a JSON file and the admin grid. The package and version
     * are taken from our own lockfile, and the rest is checked here.
     *
     * @param mixed                                             $raw
     * @param array<string, array{name:string, version:string}> $sent
     *
     * @return array{
     *     id:string,
     *     title:string,
     *     severity:string,
     *     evidence:array<string, mixed>,
     *     remediation_url:string
     * }|null
     */
    private function normaliseFinding(mixed $raw, array $sent): ?array
    {
        $package = $this->sentPackage($raw, $sent);
        $advisoryId = $raw['advisory_id'] ?? null;
        if ($package === null || !self::matches(self::ADVISORY_ID_PATTERN, $advisoryId)) {
            return null;
        }

        $cvssScore = self::cvssOrNull($raw['cvss_score'] ?? null);
        $declared = is_string($raw['severity'] ?? null) ? strtolower(trim($raw['severity'])) : '';
        if (!Severity::isValid($declared)) {
            $declared = '';
        }

        $severity = $this->resolveSeverity($cvssScore, $declared);

        $remediationUrl = $raw['remediation_url'] ?? null;
        if (!self::matches(self::REMEDIATION_URL_PATTERN, $remediationUrl)) {
            $remediationUrl = self::REMEDIATION_URL_BASE . '#' . rawurlencode($advisoryId);
        }

        return [
            'id' => self::ID,
            'title' => sprintf('%s — %s', $package['name'], $advisoryId),
            'severity' => $severity,
            'evidence' => [
                'package' => $package['name'],
                'installed_version' => $package['version'],
                'advisory_id' => $advisoryId,
                'summary' => self::plainText($raw['summary'] ?? null),
                'cvss_score' => $cvssScore,
                'declared_severity' => $declared !== '' ? $declared : null,
            ],
            'remediation_url' => $remediationUrl,
        ];
    }

    /**
     * The package of ours that a response row is about, if any.
     *
     * @param mixed                                             $raw
     * @param array<string, array{name:string, version:string}> $sent
     *
     * @return array{name:string, version:string}|null
     */
    private function sentPackage(mixed $raw, array $sent): ?array
    {
        $name = is_array($raw) ? ($raw['package'] ?? null) : null;

        return is_string($name) ? ($sent[strtolower($name)] ?? null) : null;
    }

    private static function matches(string $pattern, mixed $value): bool
    {
        return is_string($value) && preg_match($pattern, $value) === 1;
    }

    /**
     * One line without control or formatting characters (escape sequences,
     * text direction overrides), cut to a fixed length.
     */
    private static function plainText(mixed $value): string
    {
        $text = is_string($value) ? (string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $value) : '';

        return mb_substr(trim($text), 0, self::MAX_SUMMARY_LENGTH);
    }

    /**
     * Pick a severity. Prefer the CVSS-derived bucket; fall back to the
     * proxy's declared string when the score is missing; final fallback
     * is MEDIUM so a malformed-but-present advisory is still surfaced.
     */
    private function resolveSeverity(?float $cvss, string $declared): string
    {
        if ($cvss !== null) {
            foreach (self::SEVERITY_THRESHOLDS as [$threshold, $sev]) {
                if ($cvss >= $threshold) {
                    return $sev;
                }
            }
            return Severity::LOW;
        }

        if ($declared !== '' && Severity::isValid($declared)) {
            return $declared;
        }

        return Severity::MEDIUM;
    }

    /**
     * A base score from 0 to 10. Anything else is no score; an infinite
     * number would also make the JSON report impossible to write.
     */
    private static function cvssOrNull(mixed $value): ?float
    {
        $score = is_numeric($value) ? (float) $value : -1.0;

        return $score >= 0.0 && $score <= 10.0 ? $score : null;
    }

    /**
     * Build the IC-061 informational finding shape.
     */
    private function fallbackFinding(string $reason): array
    {
        return [
            'id' => self::FALLBACK_ID,
            'title' => 'OSV cross-reference unavailable',
            'severity' => Severity::LOW,
            'evidence' => [
                'status' => 'unavailable',
                'reason' => $reason,
                'proxy_url' => self::PROXY_URL,
            ],
            'remediation_url' => self::FALLBACK_REMEDIATION_URL,
        ];
    }

    /**
     * Build the IC-061 finding for a lookup that covered only some packages.
     *
     * Branch packages alone are INFO: Magento's own lockfile holds some
     * from 2.4.8 on, and the merchant cannot change that.
     *
     * @param array<string, string> $leftOut    Packages that were not sent, name → version.
     * @param int                   $unreadable Response rows this check could not use.
     */
    private function incompleteFinding(array $leftOut, int $unreadable): array
    {
        $onlyBranches = $unreadable === 0
            && preg_grep(self::BRANCH_PATTERN, $leftOut, PREG_GREP_INVERT) === [];
        $notChecked = array_map('strval', array_keys($leftOut));

        return [
            'id' => self::FALLBACK_ID,
            'title' => 'OSV cross-reference incomplete',
            'severity' => $onlyBranches ? Severity::INFO : Severity::LOW,
            'evidence' => [
                'status' => 'incomplete',
                'reason' => 'some packages were not checked for known advisories',
                'packages_not_checked' => count($notChecked),
                'packages' => array_slice($notChecked, 0, self::MAX_NAMED_PACKAGES),
                'unreadable_answers' => $unreadable,
                'proxy_url' => self::PROXY_URL,
            ],
            'remediation_url' => self::FALLBACK_REMEDIATION_URL,
        ];
    }

    /**
     * UA string for the POST. Mirrors the CSP-probe pattern so server-
     * side logs at ironcart.dev can attribute the request to a specific
     * module version.
     */
    private function userAgent(): string
    {
        return sprintf(
            'IronCart-Scan/%s (cve-cross-reference)',
            $this->moduleVersion()
        );
    }

    /**
     * Resolve the installed module version from `etc/module.xml`.
     * Falls back to `0.0.0` if the manifest is unreadable — defensive,
     * should only happen if the module deploy is broken in which case
     * the rest of the scan would already be failing.
     */
    private function moduleVersion(): string
    {
        $module = $this->moduleList->getOne(self::MODULE_NAME);
        $version = is_array($module) && isset($module['setup_version'])
            ? (string) $module['setup_version']
            : '0.0.0';
        return $version !== '' ? $version : '0.0.0';
    }
}
