<?php

// phpcs:ignoreFile -- standalone CLI helper for the sandbox. echo and exit
// are the right tools here. Started by curl-response-integration.sh inside
// the Magento container; never loaded as part of the module.
/**
 * IronCart_Scan: local HTTPS stand-in for ironcart.dev.
 *
 *   php curl-response-stub-server.php <cert.pem> <dir>
 *
 * Answers every request with the case named in <dir>/case and appends one
 * JSON line per request to <dir>/requests. The answers follow
 * app/api/cve/route.ts and app/api/scan/ingest/route.ts in IronCartWeb.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

[, $cert, $dir] = $argv;

$server = stream_socket_server(
    'ssl://127.0.0.1:443',
    $errno,
    $error,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl' => ['local_cert' => $cert]])
);
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$error}\n");
    exit(1);
}
touch($dir . '/ready');

/** One advisory, for the batch that holds the Magento core package. */
$findings = static function (string $body): array {
    foreach (json_decode($body, true)['packages'] ?? [] as $package) {
        if ($package['name'] === 'magento/product-community-edition') {
            return [[
                'package' => $package['name'],
                'version' => $package['version'],
                'advisory_id' => 'CVE-2099-0001',
                'severity' => 'critical',
                'summary' => 'Stub advisory for the sandbox',
                'cvss_score' => null,
                'remediation_url' => 'https://ironcart.dev/docs/checks/IC-060#CVE-2099-0001',
            ]];
        }
    }
    return [];
};

/** Links the module must not show. */
$urls = [
    'http' => 'http://ironcart.dev/x',
    'escape' => "https://ironcart.dev/\u{1b}[31m",
    'newline' => "https://ironcart.dev/\n",
    'other-host' => 'https://other.example/scan/x',
    'user-part' => 'https://ironcart.dev@other.example/x',
    'host-suffix' => 'https://ironcart.dev.other.example/x',
];

while (true) {
    // False when the client refuses the certificate; keep serving.
    $client = @stream_socket_accept($server, -1);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 10);

    [$method, $path] = explode(' ', trim((string) fgets($client)) . '  ');
    $headers = [];
    while (($line = fgets($client)) !== false && trim($line) !== '') {
        [$name, $value] = explode(':', $line, 2);
        $headers[strtolower(trim($name))] = trim($value);
    }
    if (strtolower($headers['expect'] ?? '') === '100-continue') {
        fwrite($client, "HTTP/1.1 100 Continue\r\n\r\n");
    }
    $body = (string) stream_get_contents($client, (int) ($headers['content-length'] ?? 0));

    $case = trim((string) file_get_contents($dir . '/case'));
    file_put_contents($dir . '/requests', json_encode([
        'method' => $method,
        'path' => $path,
        'case' => $case,
        'packages' => $path === '/api/cve' ? count(json_decode($body, true)['packages'] ?? []) : null,
    ], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);

    // The case is an HTTP status, optionally followed by the kind of body.
    [$status, $kind] = explode(' ', $case . ' ');
    if ($method === 'HEAD') {
        $reply = '';
    } elseif ($kind === 'malformed') {
        $reply = '{"findings": [';
    } elseif ($kind === 'html') {
        $reply = '<html>STUB-RESPONSE-BODY</html>';
    } elseif ($kind === 'large') {
        // Valid JSON over the cap of both clients (256 KiB and 5 MiB).
        $reply = json_encode(['findings' => [], 'view_url' => 'https://ironcart.dev/scan/large',
            'padding' => str_repeat('x', 6 * 1024 * 1024)]);
    } elseif ($kind === 'object') {
        $reply = '{"findings": {}}';
    } elseif (isset($urls[$kind])) {
        $reply = json_encode(['view_url' => $urls[$kind], 'upgrade_url' => $urls[$kind]]);
    } elseif ($status === '503') {
        $reply = json_encode(['error' => 'Not every package could be looked up',
            'not_looked_up' => [['name' => 'magento/product-community-edition', 'version' => '2.4.7']]]);
    } elseif ((int) $status >= 300) {
        $reply = json_encode(['error' => 'STUB-RESPONSE-BODY', 'upgrade_url' => 'https://ironcart.dev/pricing?from=stub']);
    } elseif ($path === '/api/cve') {
        $reply = json_encode(['findings' => $findings($body)]);
    } else {
        $reply = json_encode(['scan_run_id' => 'stub', 'view_token' => 'stub',
            'view_url' => 'https://ironcart.dev/scan/stub-view', 'uploaded_at' => '2026-01-01T00:00:00Z']);
    }

    @fwrite($client, "HTTP/1.1 {$status} Stub\r\nContent-Type: application/json\r\n"
        . ((int) $status === 302 ? "Location: https://ironcart.dev/redirected\r\n" : '')
        . "Content-Security-Policy: default-src 'self'\r\n"
        . 'Content-Length: ' . strlen($reply) . "\r\nConnection: close\r\n\r\n" . $reply);
    fclose($client);
}
