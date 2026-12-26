<?php

// phpcs:ignoreFile -- standalone CLI helper for the sandbox. echo and exit
// are the right tools here. Run by curl-response-integration.sh inside the
// Magento container; never loaded as part of the module.
/**
 * IronCart_Scan: calls the three shipped cURL clients against the local
 * HTTPS stub and compares what they return. Exits 1 if any case is wrong.
 *
 *   php -d curl.cainfo=<cert.pem> curl-response-probe.php <dir>
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

use IronCart\Scan\Check\Cve\CurlCveProxyClient;
use IronCart\Scan\Check\Runtime\Csp\CurlCspProbeClient;
use IronCart\Scan\Check\Upload\CurlUploadClient;

require '/var/www/html/vendor/autoload.php';

$dir = $argv[1];
$failures = 0;

/** Runs one call; returns [result, number of requests, bytes echoed]. */
$call = static function (string $case, callable $request) use ($dir): array {
    file_put_contents($dir . '/case', $case);
    file_put_contents($dir . '/requests', '');
    ob_start();
    $result = $request();
    $echoed = strlen((string) ob_get_clean());
    return [$result, count(file($dir . '/requests')), $echoed];
};

$check = static function (string $label, array $expected, array $actual) use (&$failures): void {
    $ok = $expected === $actual;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'ok    ' : '::error::') . $label . ': ' . json_encode($actual, JSON_UNESCAPED_SLASHES)
        . ($ok ? '' : ' expected ' . json_encode($expected, JSON_UNESCAPED_SLASHES)) . "\n";
};

$packages = ['packages' => [['name' => 'magento/product-community-edition', 'version' => '2.4.7']]];
$cve = static fn () => (new CurlCveProxyClient())->post('https://ironcart.dev/api/cve', $packages, 'probe');
foreach ([
    // case => [advisory id returned, or null for "no usable answer"]
    '200' => 'CVE-2099-0001',
    '200 malformed' => null,
    '200 html' => null,
    '200 object' => null,
    '200 large' => null,
    '302' => null,
    '400' => null,
    '429' => null,
    '500' => null,
    '503' => null,
] as $case => $advisory) {
    [$result, $requests, $echoed] = $call((string) $case, $cve);
    $check("CurlCveProxyClient, {$case}", [$advisory, 1, 0], [
        $result === null ? null : ($result['findings'][0]['advisory_id'] ?? 'no findings'),
        $requests,
        $echoed,
    ]);
}

// Links the module must not show, as view_url (201) and upgrade_url (402).
$badLinks = [];
foreach (['http', 'escape', 'newline', 'other-host', 'user-part', 'host-suffix'] as $kind) {
    $badLinks["201 {$kind}"] = ['ok', null, null, 1];
    $badLinks["402 {$kind}"] = ['quota_exceeded', null, null, 1];
}

$upload = static fn () => (new CurlUploadClient())
    ->post('https://ironcart.dev/api/scan/ingest', ['schema_version' => '1'], 'token', 'probe', 'ironcart.dev');
foreach ([
    // case => [category, view_url, upgrade_url, number of requests]
    '201' => ['ok', 'https://ironcart.dev/scan/stub-view', null, 1],
    '201 malformed' => ['ok', null, null, 1],
    // The server took the upload, so it must not be sent again.
    '201 large' => ['ok', null, null, 1],
    '302' => ['other', null, null, 1],
    '401' => ['auth', null, null, 1],
    '402' => ['quota_exceeded', null, 'https://ironcart.dev/pricing?from=stub', 1],
    '500' => ['server', null, null, 2],
] + $badLinks as $case => $expected) {
    [$result, $requests, $echoed] = $call((string) $case, $upload);
    $check("CurlUploadClient, {$case}", [...$expected, 0], [
        $result->category,
        $result->viewUrl,
        $result->upgradeUrl,
        $requests,
        $echoed,
    ]);
}

[$result, $requests, $echoed] = $call(
    '200',
    static fn () => (new CurlCspProbeClient())->head('https://ironcart.dev/', 'probe')
);
$check('CurlCspProbeClient, 200', ["default-src 'self'", 1, 0], [
    $result['content-security-policy'] ?? null,
    $requests,
    $echoed,
]);

exit($failures === 0 ? 0 : 1);
