<?php

// phpcs:ignoreFile -- standalone CLI probe for the docker-compose sandbox,
// never loaded as part of the module's autoload graph.
/**
 * IronCart_Scan: where are the module's secrets? (sandbox only, #277)
 *
 * Prints one line per secret: whether app/etc/config.php and
 * app/etc/env.php hold it at any scope, and the value the module reads.
 * Used by config-dump-integration.sh with made-up secrets.
 *
 *   php config-dump-probe.php <magento-root>
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

use IronCart\Scan\Check\License\LicenseConfig;
use IronCart\Scan\Check\Upload\UploadConfig;
use IronCart\Scan\Recon\ConnectionConfig;
use Magento\Framework\App\Bootstrap;

require $argv[1] . '/app/bootstrap.php';

$objectManager = Bootstrap::create(BP, $_SERVER)->getObjectManager();

$holds = static function (string $file, string $path): string {
    $system = (include BP . '/app/etc/' . $file)['system'] ?? [];
    $scopes = array_merge(
        [$system['default'] ?? []],
        array_values($system['websites'] ?? []),
        array_values($system['stores'] ?? [])
    );
    [$section, $group, $field] = explode('/', $path);
    foreach ($scopes as $scope) {
        if (isset($scope[$section][$group][$field])) {
            return 'yes';
        }
    }

    return 'no';
};

$values = [
    UploadConfig::PATH_TOKEN => $objectManager->get(UploadConfig::class)->token(),
    LicenseConfig::PATH_BLOB => $objectManager->get(LicenseConfig::class)->blob(),
    ConnectionConfig::PATH_CONNECTION_KEY =>
        (string) $objectManager->get(ConnectionConfig::class)->connectionKey()?->secret(),
];
foreach ($values as $path => $value) {
    printf(
        "%s config.php=%s env.php=%s value=%s\n",
        $path,
        $holds('config.php', $path),
        $holds('env.php', $path),
        $value
    );
}
