<?php

/**
 * IronCart_Scan — IC-005: Adobe August 2026 isolated patch (CVE-2026-71362).
 *
 * CVE-2026-71362 (APSB26-92, 2026-08-11) is an incorrect authorization flaw
 * that needs no login. CISA added it to its list of exploited
 * vulnerabilities on 2026-09-24. Adobe lists every release up to 2.4.4-p18,
 * 2.4.5-p17, 2.4.6-p15, 2.4.7-p10, 2.4.8-p5 and 2.4.9 as affected and fixes
 * it only with the `2026-aug` isolated patch files, which do not change the
 * Composer version. IC-001 / IC-002 therefore cannot tell a patched store
 * from an unpatched one; this check reads the patched file directly, as
 * IC-003 and IC-004 do.
 *
 * Signature derivation (IronCartLabs/IronCartM2#300): Adobe's patch registry
 * (https://repo.magento.com/patch/patch-registry.json) names the
 * `<version>-2026-08-001-CE` file as the only fix on all six lines. Adobe
 * does not say which change in it belongs to which CVE. SIGNATURE_FILE is
 * the patch's only change to customer account code, and Sansec describes the
 * fix as a change to how the account session handles customer identity
 * (https://sansec.io/research/adobe-commerce-account-takeover-apsb26-92), so
 * that link is an inference. The file shows whether the August patch is
 * applied either way.
 *
 * The published files for 2.4.6-p15, 2.4.7-p10, 2.4.8-p5 and 2.4.9 change
 * SIGNATURE_FILE identically. The 2.4.5-p17 file is not public, but the
 * registry gives it the same SHA-256 as the public 2.4.6-p15 file. The
 * 2.4.4-p18 file is not public and has a different SHA-256, so the signature
 * is unverified there: old code on that version gives INFO, not CRITICAL.
 * Earlier 2.4.4 releases have no Adobe patch at all, so old code there is
 * CRITICAL.
 *
 * Findings:
 *
 *   - `IC-005` CRITICAL — the file still carries the pre-patch code
 *   - `IC-005` INFO     — the store could not be classified: the file is
 *                         missing, unreadable or customised, or the version
 *                         is one the signature is unverified for
 *   - no finding         — the file carries the patch
 *
 * A vulnerable verdict needs the old code to be recognised. It is never
 * inferred from a missing marker. A patched verdict needs the whole block that
 * holds the fix, unbroken, so a rejected, commented-out or altered line in it
 * is not reported as patched. The check does not test the store, does not look
 * for signs of past misuse, and cannot see a module that replaces the core
 * class or old code that PHP still runs from OPcache.
 *
 * Read-only. Makes no outbound network calls.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\PatchLevel;

use IronCart\Scan\Check\CheckInterface;
use IronCart\Scan\Check\Filesystem\MagentoRoot;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\ProductMetadataInterface;

/**
 * IC-005 — detect a missing Adobe August 2026 isolated patch by file signature.
 */
class Cve202671362PatchCheck implements CheckInterface
{
    public const ID = 'IC-005';

    public const REMEDIATION_URL = 'https://ironcart.dev/docs/checks/IC-005';

    public const STATE_PATCHED = 'patched';

    public const STATE_VULNERABLE = 'vulnerable';

    public const STATE_UNKNOWN = 'unknown';

    /**
     * Adobe KB article that links the patch downloads per Magento line.
     */
    private const PATCH_KB_URL =
        'https://experienceleague.adobe.com/en/docs/experience-cloud-kcs/kbarticles/ka-40380';

    /**
     * File the signature is read from, relative to the Magento root.
     */
    private const SIGNATURE_FILE = 'vendor/magento/module-customer/Controller/Account/Edit.php';

    /**
     * Code the patch splits up. Present in every release up to 2.4.9.
     */
    private const VULNERABLE_MARKER =
        "        if (!empty(\$data)) {\n            \$this->dataObjectHelper->populateWithArray(";

    /**
     * Block that holds the fix, with the unchanged line on each side of it.
     * It must be present as whole, consecutive lines.
     *
     * @var list<string>
     */
    private const PATCHED_BLOCK = [
        '        $customerDataObject = $this->customerRepository->getById($customerId);',
        '        if (!empty($data)) {',
        '            $customerForm = $this->formFactory->create(',
        '                CustomerMetadataInterface::ENTITY_TYPE_CUSTOMER,',
        '                EditPost::FORM_DATA_EXTRACTOR_CODE',
        '            );',
        '            $data = array_intersect_key($data, $customerForm->getAllowedAttributes());',
        '',
        '            $this->dataObjectHelper->populateWithArray(',
        '                $customerDataObject,',
        '                $data,',
        '                \Magento\Customer\Api\Data\CustomerInterface::class',
        '            );',
        '',
        '            $customerDataObject->setId($customerId);',
        '        }',
        '',
        '        $this->session->setCustomerData($customerDataObject);',
    ];

    /**
     * Version whose August patch file is not public, so the signature could
     * not be checked against it.
     */
    private const UNVERIFIED_VERSION = '2.4.4-p18';

    /**
     * Upper bound on bytes read. The core file is well under 10 KiB; anything
     * larger than this is not a recognisable core file.
     */
    private const MAX_FILE_BYTES = 1048576;

    private const REMEDIATION_TEXT =
        'Update to the latest -pN release on your Magento line, then apply every file for your edition from '
        . 'Adobe\'s August 2026 isolated patch (APSB26-92), linked from ' . self::PATCH_KB_URL . ' . Adobe '
        . 'builds the patch only for the latest -pN and requires the earlier monthly patches, starting with '
        . 'July 2026, to be applied first and in order. Confirm with Adobe\'s Commerce Version Tool '
        . '(vendor/bin/patch-status). Then reload PHP-FPM on every node, because OPcache can keep the old code '
        . 'running after the file is patched. Adobe does not say which change in the patch fixes this CVE. This '
        . 'check reads the patch\'s only change to customer account code. It does NOT test the store, see which '
        . 'code PHP is running or modules that replace the core class, or look for signs of past misuse.';

    private const EXPLANATION_UNKNOWN_FILE =
        'The patch signature file was missing, unreadable, or did not match the known pre- or post-patch '
        . 'code, so this store could not be classified. Expected layout is a Composer install with core under '
        . 'vendor/magento/. Verify manually that the August 2026 patch is applied.';

    private const EXPLANATION_UNVERIFIED_VERSION =
        'Adobe lists this version as affected. The file matches the code before the August 2026 patch on other '
        . 'Magento lines, but Adobe provides the patch for this version only to licensed customers, so this '
        . 'signature has not been verified against it and a patched store may look the same. Treat the store '
        . 'as unpatched until vendor/bin/patch-status confirms the August 2026 patch.';

    /**
     * @param MagentoRoot $root
     * @param ProductMetadataInterface $productMetadata
     */
    public function __construct(
        private readonly MagentoRoot $root,
        private readonly ProductMetadataInterface $productMetadata
    ) {
    }

    /**
     * @inheritDoc
     */
    public function run(): array
    {
        $state = $this->classify($this->root->join(self::SIGNATURE_FILE));
        if ($state === self::STATE_PATCHED) {
            return [];
        }

        $version = (string) $this->productMetadata->getVersion();
        $evidence = [
            'cve' => 'CVE-2026-71362',
            'bulletin' => 'APSB26-92',
            'patch' => '2026-aug',
            'version' => $version,
            'files' => [self::SIGNATURE_FILE => $state],
            'remediation' => self::REMEDIATION_TEXT,
        ];

        if ($state === self::STATE_VULNERABLE && $version !== self::UNVERIFIED_VERSION) {
            return [$this->finding(
                Severity::CRITICAL,
                'Adobe August 2026 patch for CVE-2026-71362 (APSB26-92, exploited in the wild) is not applied',
                $evidence
            )];
        }

        $evidence['explanation'] = $state === self::STATE_VULNERABLE
            ? self::EXPLANATION_UNVERIFIED_VERSION
            : self::EXPLANATION_UNKNOWN_FILE;

        return [$this->finding(
            Severity::INFO,
            'CVE-2026-71362 patch status could not be determined',
            $evidence
        )];
    }

    /**
     * Classify the signature file.
     *
     * @param string $absolute
     */
    private function classify(string $absolute): string
    {
        if (!is_file($absolute) || !is_readable($absolute)) {
            return self::STATE_UNKNOWN;
        }

        $source = @file_get_contents($absolute, false, null, 0, self::MAX_FILE_BYTES);
        if (!is_string($source) || $source === '') {
            return self::STATE_UNKNOWN;
        }

        $source = str_replace("\r\n", "\n", $source);
        $vulnerable = str_contains($source, self::VULNERABLE_MARKER);
        $patched = str_contains($source, "\n" . implode("\n", self::PATCHED_BLOCK) . "\n");

        if ($vulnerable && !$patched) {
            return self::STATE_VULNERABLE;
        }

        if ($patched && !$vulnerable) {
            return self::STATE_PATCHED;
        }

        return self::STATE_UNKNOWN;
    }

    /**
     * Build one finding.
     *
     * @param string $severity
     * @param string $title
     * @param array<string,mixed> $evidence
     * @return array{id:string,title:string,severity:string,evidence:array<string,mixed>,remediation_url:string}
     */
    private function finding(string $severity, string $title, array $evidence): array
    {
        return [
            'id' => self::ID,
            'title' => $title,
            'severity' => $severity,
            'evidence' => $evidence,
            'remediation_url' => self::REMEDIATION_URL,
        ];
    }
}
