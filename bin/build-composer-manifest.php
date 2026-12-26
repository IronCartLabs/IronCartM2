<?php

/**
 * IronCart_Scan — composer-lock manifest generator for IC-072.
 *
 * Runs `composer create-project --no-interaction --no-install
 * magento/project-community-edition:<version>` into a tmpdir, then
 * `composer update --no-install` there to write `composer.lock`, parses
 * it, and writes
 * `etc/manifests/composer-sha1-community-<version>.json` in the schema the
 * runtime check expects.
 *
 * Usage (via the `composer-manifests` Makefile target):
 *
 *     php bin/build-composer-manifest.php --version=2.4.7-p5
 *     php bin/build-composer-manifest.php --version=2.4.7-p5 --output=/tmp/manifest.json
 *
 * The script makes outbound network calls (composer resolves against
 * repo.magento.com); it is a BUILD-TIME tool only and is NOT invoked from
 * the runtime scanner.
 *
 * `--no-install` is passed because we only need the lockfile — no
 * `vendor/` extraction. This speeds the build up; `ext-*` platform
 * requirements are ignored during the resolve so the full Magento
 * extension set is not needed either.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

const PROJECT_PACKAGE = 'magento/project-community-edition';
const SCHEMA_VERSION = 'v0';
const SUPPORTED_EDITION = 'community';
const ALGORITHM = 'sha1';

/**
 * Advisory IDs that may not block the version resolve, per Magento version
 * (#265). Written only to the temporary project's composer.json, which is
 * deleted after the build. Never part of a manifest or of this module's
 * composer.json. Every other advisory still blocks.
 *
 * Magento 2.4.9 requires predis/predis ^2.0 and all 2.x releases are
 * covered by these three. The reason for each ID and the removal condition
 * are on SANDBOX_PREDIS2_ADVISORY_IGNORES in .github/workflows/ci.yml;
 * remove both together. Do not add IDs without agent:security review.
 */
const ADVISORY_IGNORES = [
    '2.4.9' => ['PKSA-9dc3-9gw5-3ypy', 'PKSA-hqv4-17sz-1xjt', 'PKSA-b567-hr8h-6y87'],
];

main($argv);

function main(array $argv): void
{
    $options = parseOptions(array_slice($argv, 1));

    if ($options['help']) {
        printUsage();
        exit(0);
    }
    if ($options['version'] === '') {
        fwrite(STDERR, "ERROR: --version=<tag> is required\n\n");
        printUsage();
        exit(2);
    }

    $version = $options['version'];
    $outputPath = $options['output'] !== ''
        ? $options['output']
        : dirname(__DIR__) . '/etc/manifests/composer-sha1-' . SUPPORTED_EDITION . '-' . $version . '.json';

    fwrite(STDOUT, "Building composer-sha1 manifest for " . PROJECT_PACKAGE . ":{$version}...\n");

    $workdir = sys_get_temp_dir() . '/ironcart-composer-manifest-' . bin2hex(random_bytes(6));
    if (!mkdir($workdir, 0o755, true)) {
        fwrite(STDERR, "ERROR: failed to create workdir {$workdir}\n");
        exit(1);
    }

    try {
        composerCreateProject($version, $workdir);
        $lockPath = $workdir . '/composer.lock';
        if (!is_file($lockPath)) {
            fwrite(STDERR, "ERROR: composer.lock not produced at {$lockPath}\n");
            exit(1);
        }
        $entries = parseLockShasums($lockPath);
        writeManifest($outputPath, $version, $entries);
        fwrite(STDOUT, "Wrote " . count($entries) . " entries to {$outputPath}\n");
    } finally {
        recursiveDelete($workdir);
    }
}

function parseOptions(array $args): array
{
    $opts = ['version' => '', 'output' => '', 'help' => false];
    foreach ($args as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            $opts['help'] = true;
        } elseif (str_starts_with($arg, '--version=')) {
            $opts['version'] = substr($arg, strlen('--version='));
        } elseif (str_starts_with($arg, '--output=')) {
            $opts['output'] = substr($arg, strlen('--output='));
        } else {
            fwrite(STDERR, "WARN: ignoring unknown argument {$arg}\n");
        }
    }
    return $opts;
}

function printUsage(): void
{
    fwrite(STDOUT, <<<USAGE
Usage: php bin/build-composer-manifest.php --version=<tag> [--output=<path>]

  --version=<tag>   Magento Open Source version (e.g. 2.4.7-p5). Required.
  --output=<path>   Override the default output path
                    (etc/manifests/composer-sha1-community-<version>.json).
  -h, --help        Show this message.

Requires `composer` on PATH. Network access is required at build time.
Adobe Commerce coverage is intentionally out of scope; coverage runs
server-side in the v3 hosted backend where paid composer auth lives.

USAGE);
}

function composerCreateProject(string $version, string $workdir): void
{
    // Defence-in-depth — tag comes from CLI, never from the runtime check.
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $version)) {
        fwrite(STDERR, "ERROR: refusing to create-project with unexpected version: {$version}\n");
        exit(1);
    }
    // Step 1: fetch the root project package only. Its dist is a bare
    // composer.json (no composer.lock), so `--no-install` here produces no
    // lockfile on its own. The 2.4.x project package is not on Packagist,
    // hence the explicit repo.magento.com repository URL. secure-http
    // stays at its default (on).
    // `--no-scripts` / `--no-plugins` keep third-party code from running.
    runComposer(sprintf(
        'composer create-project --no-interaction --no-install --no-progress --no-scripts --no-plugins'
            . ' --repository-url=https://repo.magento.com/ %s %s %s',
        escapeshellarg(PROJECT_PACKAGE),
        escapeshellarg($workdir),
        escapeshellarg($version)
    ));
    ignoreAdvisories($workdir . '/composer.json', ADVISORY_IGNORES[$version] ?? []);
    // Step 2: resolve and write composer.lock without extracting vendor/.
    // Extension requirements are ignored because they do not change which
    // dist (and so which shasum) gets locked; the PHP version still counts.
    runComposer(sprintf(
        'composer update --working-dir=%s --no-interaction --no-install --no-progress --no-scripts --no-plugins'
            . ' --ignore-platform-req=%s',
        escapeshellarg($workdir),
        escapeshellarg('ext-*')
    ));
}

/**
 * Lift version blocking for the given advisory IDs in the temporary project.
 *
 * @param list<string> $ids
 */
function ignoreAdvisories(string $composerJsonPath, array $ids): void
{
    if ($ids === []) {
        return;
    }
    // Decoded to objects, not arrays, so empty `{}` values survive.
    $project = json_decode((string)file_get_contents($composerJsonPath), false, 32, JSON_THROW_ON_ERROR);
    $project->config ??= new stdClass();
    $project->config->audit ??= new stdClass();
    $project->config->audit->ignore ??= new stdClass();
    foreach ($ids as $id) {
        $project->config->audit->ignore->{$id} = [
            'apply' => 'block',
            'reason' => 'IronCartM2#265: no fixed release that this Magento version accepts. Lockfile-only build.',
        ];
    }
    $json = json_encode($project, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($composerJsonPath, $json . "\n") === false) {
        fwrite(STDERR, "ERROR: failed to write {$composerJsonPath}\n");
        exit(1);
    }
    fwrite(STDOUT, '  Advisories not blocking this resolve: ' . implode(', ', $ids) . "\n");
}

function runComposer(string $cmd): void
{
    fwrite(STDOUT, "  $cmd\n");
    passthru($cmd, $exit);
    if ($exit !== 0) {
        fwrite(STDERR, "ERROR: composer exited with status {$exit}\n");
        exit(1);
    }
}

/**
 * Walk composer.lock and emit `<vendor>/<package> => dist.shasum`.
 * Packages without a `dist.shasum` are omitted.
 *
 * Both `packages` and `packages-dev` are merged — a tampered dev tool
 * is still tampered code on disk at runtime.
 *
 * @return array<string,string>
 */
function parseLockShasums(string $lockPath): array
{
    $raw = file_get_contents($lockPath);
    if ($raw === false) {
        fwrite(STDERR, "ERROR: failed to read {$lockPath}\n");
        exit(1);
    }
    try {
        $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        fwrite(STDERR, "ERROR: invalid JSON in {$lockPath}: " . $e->getMessage() . "\n");
        exit(1);
    }
    if (!is_array($decoded)) {
        fwrite(STDERR, "ERROR: unexpected composer.lock shape\n");
        exit(1);
    }

    $entries = [];
    foreach (['packages', 'packages-dev'] as $bucket) {
        $list = $decoded[$bucket] ?? [];
        if (!is_array($list)) {
            continue;
        }
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = $entry['name'] ?? null;
            $dist = $entry['dist'] ?? null;
            if (!is_string($name) || $name === '' || !is_array($dist)) {
                continue;
            }
            $shasum = $dist['shasum'] ?? null;
            if (!is_string($shasum) || $shasum === '') {
                continue;
            }
            $entries[$name] = strtolower($shasum);
        }
    }

    ksort($entries);
    return $entries;
}

/**
 * @param array<string,string> $entries
 */
function writeManifest(string $outputPath, string $version, array $entries): void
{
    $dir = dirname($outputPath);
    if (!is_dir($dir) && !mkdir($dir, 0o755, true) && !is_dir($dir)) {
        fwrite(STDERR, "ERROR: failed to create {$dir}\n");
        exit(1);
    }
    $payload = [
        'schema_version' => SCHEMA_VERSION,
        'edition' => SUPPORTED_EDITION,
        'version' => $version,
        'source' => 'composer create-project ' . PROJECT_PACKAGE,
        'source_ref' => $version,
        'generated_at' => gmdate('Y-m-d'),
        'algorithm' => ALGORITHM,
        'entries' => $entries,
    ];
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        fwrite(STDERR, "ERROR: failed to encode manifest as JSON\n");
        exit(1);
    }
    if (file_put_contents($outputPath, $json . "\n") === false) {
        fwrite(STDERR, "ERROR: failed to write {$outputPath}\n");
        exit(1);
    }
}

function recursiveDelete(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    /** @var SplFileInfo $item */
    foreach ($iterator as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @chmod($item->getPathname(), 0o644);
            @unlink($item->getPathname());
        }
    }
    @rmdir($path);
}
