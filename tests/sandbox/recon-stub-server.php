<?php

// phpcs:ignoreFile -- standalone CLI helper for the sandbox. echo and exit
// are the right tools here. Started by recon-push-integration.sh inside the
// Magento container; never loaded as part of the module.
/**
 * IronCart_Scan: local HTTPS stand-in for /api/magento-recon/events.
 *
 *   RECON_STUB_SECRET=... php recon-stub-server.php <cert.pem> <port> <dir>
 *
 * Answers each request with the next word in <dir>/answers (an HTTP status,
 * or `202-large` for a 202 with a 2 MiB body) and appends one JSON line per
 * request to <dir>/requests. Checks the signature on its own, following
 * `verifyModuleIngestSignature()` in IronCartWeb, not the module's signer.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

[, $cert, $port, $dir] = $argv;
$secret = (string) getenv('RECON_STUB_SECRET');

$server = stream_socket_server(
    'ssl://127.0.0.1:' . $port,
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

while (true) {
    // False when the client refuses the certificate; keep serving.
    $client = @stream_socket_accept($server, -1);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 10);

    $requestLine = trim((string) fgets($client));
    $headers = [];
    while (($line = fgets($client)) !== false && trim($line) !== '') {
        [$name, $value] = explode(':', $line, 2);
        $headers[strtolower(trim($name))] = trim($value);
    }
    if (strtolower($headers['expect'] ?? '') === '100-continue') {
        fwrite($client, "HTTP/1.1 100 Continue\r\n\r\n");
    }
    $body = (string) stream_get_contents($client, (int) ($headers['content-length'] ?? 0));

    $signature = $headers['x-ironcart-module-signature'] ?? '';
    $valid = preg_match(
        '/^v1,store=([0-9a-f-]{36}),t=(\d+),nonce=([A-Za-z0-9_-]{22,128}),sha256=([0-9a-f]{64})$/',
        $signature,
        $m
    ) === 1
        && abs(time() - (int) $m[2]) <= 300
        && hash_equals(hash_hmac('sha256', "{$m[1]}.{$m[2]}.{$m[3]}.{$body}", $secret), $m[4]);

    $answers = preg_split('/\s+/', (string) file_get_contents($dir . '/answers'), -1, PREG_SPLIT_NO_EMPTY);
    $answer = array_shift($answers) ?? '500';
    file_put_contents($dir . '/answers', implode(' ', $answers));

    file_put_contents($dir . '/requests', json_encode([
        'request' => $requestLine,
        'answer' => $answer,
        'signature_valid' => $valid,
        'nonce' => $m[3] ?? null,
        'user_agent' => $headers['user-agent'] ?? null,
        'cookie' => $headers['cookie'] ?? null,
        'body' => $body,
    ], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);

    // The text must never show up in the module's output or logs.
    $reply = json_encode(['error' => 'STUB-RESPONSE-BODY']);
    if ($answer === '202-large') {
        $reply = str_repeat('x', 2 * 1024 * 1024);
    }
    @fwrite($client, 'HTTP/1.1 ' . (int) $answer . " Stub\r\nContent-Type: application/json\r\n"
        . ((int) $answer === 429 ? "Retry-After: 17\r\n" : '')
        . 'Content-Length: ' . strlen($reply) . "\r\nConnection: close\r\n\r\n" . $reply);
    fclose($client);
}
