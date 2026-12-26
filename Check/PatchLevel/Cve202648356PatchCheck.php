<?php

/**
 * IronCart_Scan — IC-004: Adobe July 2026 isolated patch (CVE-2026-48356).
 *
 * CVE-2026-48356 (APSB26-73, 2026-07-14) is an unrestricted file upload that
 * needs no login. CISA lists it as exploited since 2026-10-27. Adobe lists
 * every release up to 2.4.4-p18, 2.4.5-p17, 2.4.6-p15, 2.4.7-p10, 2.4.8-p5
 * and 2.4.9 as affected and fixes it only with the `2026-jul` isolated patch
 * files, which do not change the Composer version. IC-001 / IC-002 therefore
 * cannot tell a patched store from an unpatched one; this check reads the
 * patched files directly, as IC-003 does for CVE-2026-75650.
 *
 * Signature derivation (IronCartLabs/IronCartM2#261): Adobe's patch registry
 * (https://repo.magento.com/patch/patch-registry.json) names the
 * `<version>-2026-07-001-CE` file as the fix on all six lines. The published
 * files for 2.4.6-p15, 2.4.7-p10, 2.4.8-p5 and 2.4.9 change the lines used
 * below identically, and the later 2026 monthly patches do not touch them.
 * Only places where the old code can be recognised are used, so a vulnerable
 * verdict is never inferred from a marker's absence. A patched verdict needs
 * the whole block that holds the change, unbroken, so a commented-out or
 * altered line in it is not reported as patched (#302). A file with the old
 * code and any trace of the new line is unknown.
 *
 * Adobe serves the 2.4.4-p18 and 2.4.5-p17 files only to licensed customers,
 * so the signature is unverified there. On those two versions old code gives
 * INFO, not CRITICAL. Earlier releases on both lines have no Adobe patch at
 * all, so old code there is CRITICAL.
 *
 * Findings:
 *
 *   - `IC-004` CRITICAL — at least one signature file still carries the
 *                         pre-patch code
 *   - `IC-004` INFO     — the store could not be classified: a file is
 *                         missing, unreadable or customised, or the version
 *                         is one the signature is unverified for
 *   - `IC-004` INFO     — every signature file carries the patch, but the
 *                         store lacks the upload code change described below
 *   - no finding         — every signature file carries the patch and the
 *                         upload code change is present
 *
 * Adobe states that the July patch fixes the CVE. GHSA-p3ch-8535-fp8j ties it
 * to the REST cart-item custom-option upload and references magento2 commit
 * 796c4ce, which adds the file in UPLOAD_CHANGE_FILE. 2.4.9 has that change;
 * 2.4.6-p15, 2.4.7-p10 and 2.4.8-p5 do not, and their July patch files do not
 * add it. On such a store the check cannot confirm that the upload is closed,
 * so it says that instead of returning a clean result. It tests for the file,
 * not the version, so the finding stops if Adobe ships the change later.
 *
 * This check does not test the endpoint or look for files already uploaded.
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
 * IC-004 — detect a missing Adobe July 2026 isolated patch by file signature.
 */
class Cve202648356PatchCheck implements CheckInterface
{
    public const ID = 'IC-004';

    public const REMEDIATION_URL = 'https://ironcart.dev/docs/checks/IC-004';

    public const STATE_PATCHED = 'patched';

    public const STATE_VULNERABLE = 'vulnerable';

    public const STATE_UNKNOWN = 'unknown';

    /**
     * Adobe KB article that links the patch downloads per Magento line.
     */
    private const PATCH_KB_URL =
        'https://experienceleague.adobe.com/en/docs/experience-cloud-kcs/kbarticles/ka-37421';

    /**
     * File added by magento2 commit 796c4ce, which validates files sent
     * through the REST cart-item custom options. Shipped from 2.4.9.
     */
    private const UPLOAD_CHANGE_FILE =
        'vendor/magento/module-catalog/Model/Product/Option/Type/File/ImageContentProcessor.php';

    /**
     * Versions whose July patch file is not public, so the signature could
     * not be checked against it.
     *
     * @var list<string>
     */
    private const UNVERIFIED_VERSIONS = ['2.4.4-p18', '2.4.5-p17'];

    /**
     * Upper bound on bytes read per file. The signature files are all well
     * under 50 KiB; anything larger is not a recognisable core file.
     */
    private const MAX_FILE_BYTES = 1048576;

    private const REMEDIATION_TEXT =
        'Update to the latest -pN release on your Magento line, then apply every file for your edition from '
        . 'Adobe\'s July 2026 isolated patch (APSB26-73), linked from ' . self::PATCH_KB_URL . ' . Adobe '
        . 'builds the patch only for the latest -pN, and the monthly patches are not cumulative. Confirm with '
        . 'Adobe\'s Commerce Version Tool (vendor/bin/patch-status). Block web access to '
        . 'pub/media/custom_options/ and check that directory for files you do not recognise, because the '
        . 'patch does not remove files uploaded earlier. This check looks only for Adobe\'s patch; it does '
        . 'NOT test the upload endpoint or search for uploaded files.';

    private const REMEDIATION_TEXT_UPLOAD_UNCONFIRMED =
        'Confirm that your web server denies all access to pub/media/custom_options/, as Magento\'s own '
        . '.htaccess file and nginx.conf.sample do, and check that directory for files you do not recognise. '
        . 'Blocking web access does not stop the upload itself, so also consider a WAF rule that blocks file '
        . 'uploads to the REST cart item endpoints (POST and PUT to /V1/guest-carts/<cart>/items and '
        . '/V1/carts/<cart>/items, including /V1/carts/mine/items). '
        . 'Magento 2.4.9 includes the code change. This check does NOT test the upload endpoint or search '
        . 'for uploaded files.';

    private const EXPLANATION_UPLOAD_UNCONFIRMED =
        'Adobe\'s July 2026 patch is applied, and Adobe states that it fixes CVE-2026-48356 (APSB26-73). '
        . 'GitHub\'s advisory (GHSA-p3ch-8535-fp8j) links the CVE to file uploads through REST cart item '
        . 'custom options and to a code change that this store does not have. This check therefore cannot '
        . 'confirm that the upload is closed. It has not found that the store is vulnerable.';

    private const EXPLANATION_UNKNOWN_FILES =
        'One or more patch signature files were missing, unreadable, or did not match the known pre- or '
        . 'post-patch code, so this store could not be classified. Expected layout is a Composer install '
        . 'with core under vendor/magento/. Verify manually that the July 2026 patch is applied.';

    private const EXPLANATION_UNVERIFIED_VERSION =
        'Adobe lists this version as affected. The files match the code before the July 2026 patch on other '
        . 'Magento lines, but Adobe provides the patch for this version only to licensed customers, so this '
        . 'signature has not been verified against it and a patched store may look the same. Treat the store '
        . 'as unpatched until vendor/bin/patch-status confirms the July 2026 patch.';

    /**
     * Signature files, relative to the Magento root, with the code that
     * identifies the state before (`vulnerable`) and after (`patched`) the
     * patch, and the whole lines around the change (`block`), with an
     * unchanged line on each side. The first two are the patch's
     * upload-related changes: more blocked file extensions, and
     * `customer_address` no longer served as public media.
     *
     * @var array<string,array{vulnerable:string,patched:string,block:list<string>}>
     */
    private const SIGNATURES = [
        'vendor/magento/module-store/etc/config.xml' => [
            'vulnerable' => "<xhtml>xhtml</xhtml>\n                </protected_extensions>",
            'patched' => '<php8>php8</php8>',
            'block' => [
                '                    <xhtml>xhtml</xhtml>',
                '                    <hta>hta</hta>',
                '                    <mhtml>mhtml</mhtml>',
                '                    <mht>mht</mht>',
                '                    <htc>htc</htc>',
                '                    <xht>xht</xht>',
                '                    <shtm>shtm</shtm>',
                '                    <php8>php8</php8>',
                '                </protected_extensions>',
            ],
        ],
        'vendor/magento/module-customer/etc/config.xml' => [
            'vulnerable' => '<customer_address_folder>customer_address</customer_address_folder>',
            'patched' => "        </customer>\n    </default>",
            'block' => [
                '            </online_customers>',
                '        </customer>',
                '    </default>',
                '</config>',
            ],
        ],
        'vendor/magento/module-quote/Model/GuestCart/GuestCartRepository.php' => [
            'vulnerable' => 'return $this->quoteRepository->get($quoteIdMask->getQuoteId());',
            'patched' => '$this->getGuestCart->checkIsGuestCart((int)$quote->getCustomerId(), $cartId);',
            'block' => [
                '        $quoteIdMask = $this->quoteIdMaskFactory->create()->load($cartId, \'masked_id\');',
                '        $quote = $this->quoteRepository->get($quoteIdMask->getQuoteId());',
                '        $this->getGuestCart->checkIsGuestCart((int)$quote->getCustomerId(), $cartId);',
                '        return $quote;',
                '    }',
            ],
        ],
        'vendor/magento/module-catalog-inventory/Model/ResourceModel/Stock/Item.php' => [
            'vulnerable' => '} elseif ($object->getQtyCorrection() < 0) {',
            'patched' => '$safeQty = is_finite($rawQty) ? $rawQty : 0.0;',
            'block' => [
                '        if (!$object->isObjectNew() && $object->getQtyCorrection()) {',
                '            $rawQty  = (float) $object->getQtyCorrection();',
                '            $safeQty = is_finite($rawQty) ? $rawQty : 0.0;',
                '',
                '            if ($object->getQty() === null) {',
                '                $data[\'qty\'] = null;',
                '            } elseif ($safeQty < 0) {',
                '                $data[\'qty\'] = new \Zend_Db_Expr($ifNullSql . \'-\' . abs($safeQty));',
                '            } else {',
                '                $data[\'qty\'] = new \Zend_Db_Expr($ifNullSql . \'+\' . $safeQty);',
                '            }',
                '        }',
                '        return $data;',
            ],
        ],
    ];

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
        $states = [];
        foreach (self::SIGNATURES as $relative => $markers) {
            $states[$relative] = $this->classify($this->root->join($relative), $markers);
        }

        $vulnerable = in_array(self::STATE_VULNERABLE, $states, true);
        if (!$vulnerable && !in_array(self::STATE_UNKNOWN, $states, true)) {
            return $this->patchedResult($states);
        }

        $version = (string) $this->productMetadata->getVersion();

        if ($vulnerable && !in_array($version, self::UNVERIFIED_VERSIONS, true)) {
            return [$this->finding(
                Severity::CRITICAL,
                'Adobe July 2026 patch for CVE-2026-48356 (APSB26-73, exploited in the wild) is not applied',
                $this->evidence($version, $states)
            )];
        }

        $evidence = $this->evidence($version, $states);
        $evidence['explanation'] = $vulnerable
            ? self::EXPLANATION_UNVERIFIED_VERSION
            : self::EXPLANATION_UNKNOWN_FILES;

        return [$this->finding(
            Severity::INFO,
            'CVE-2026-48356 patch status could not be determined',
            $evidence
        )];
    }

    /**
     * Result for a store that has Adobe's patch in every signature file.
     *
     * @param array<string,string> $states
     * @return list<array<string,mixed>>
     */
    private function patchedResult(array $states): array
    {
        if (is_file($this->root->join(self::UPLOAD_CHANGE_FILE))) {
            return [];
        }

        $evidence = $this->evidence((string) $this->productMetadata->getVersion(), $states);
        $evidence['remediation'] = self::REMEDIATION_TEXT_UPLOAD_UNCONFIRMED;
        $evidence['missing_file'] = self::UPLOAD_CHANGE_FILE;
        $evidence['explanation'] = self::EXPLANATION_UPLOAD_UNCONFIRMED;

        return [$this->finding(
            Severity::INFO,
            'CVE-2026-48356: Adobe\'s July 2026 patch is applied, but the upload fix could not be confirmed',
            $evidence
        )];
    }

    /**
     * Classify one signature file.
     *
     * @param string $absolute
     * @param array{vulnerable:string,patched:string,block:list<string>} $markers
     */
    private function classify(string $absolute, array $markers): string
    {
        if (!is_file($absolute) || !is_readable($absolute)) {
            return self::STATE_UNKNOWN;
        }

        $source = @file_get_contents($absolute, false, null, 0, self::MAX_FILE_BYTES);
        if (!is_string($source) || $source === '') {
            return self::STATE_UNKNOWN;
        }

        $source = str_replace("\r\n", "\n", $source);
        $vulnerable = str_contains($source, $markers['vulnerable']);
        $patched = str_contains($source, "\n" . implode("\n", $markers['block']) . "\n");

        if ($patched && !$vulnerable) {
            return self::STATE_PATCHED;
        }

        // Old code next to a trace of the fix is not enough for a critical: the
        // old line may only be left in a comment.
        if ($vulnerable && !str_contains($source, $markers['patched'])) {
            return self::STATE_VULNERABLE;
        }

        return self::STATE_UNKNOWN;
    }

    /**
     * Build the shared evidence payload.
     *
     * @param string $version
     * @param array<string,string> $states
     * @return array<string,mixed>
     */
    private function evidence(string $version, array $states): array
    {
        return [
            'cve' => 'CVE-2026-48356',
            'bulletin' => 'APSB26-73',
            'patch' => '2026-jul',
            'version' => $version,
            'files' => $states,
            'remediation' => self::REMEDIATION_TEXT,
        ];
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
