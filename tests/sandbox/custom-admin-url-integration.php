<?php

// phpcs:ignoreFile -- standalone CLI smoke for the docker-compose sandbox,
// never loaded as part of the module's autoload graph.
/**
 * IronCart_Scan — custom admin URL assertion (sandbox only, #266).
 *
 * Runs the scan on a real Magento with the admin store current, which is
 * how Magento cron runs it (CronCommand sets the run code to `admin`), and
 * with "Use Custom Admin URL" values stored for store 0. Then builds the
 * upload payload and asserts it names the storefront and holds the admin
 * domain nowhere. Sends nothing.
 *
 *   php custom-admin-url-integration.php <magento-root> <storefront-url> <admin-host> <on|off>
 *
 * The last argument is whether the caller turned HTTPS on for the
 * storefront. IC-022 must report the storefront when it is off (#283).
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

use IronCart\Scan\Check\CheckRegistry;
use IronCart\Scan\Check\Runtime\Csp\CspProbeRunner;
use IronCart\Scan\Check\Upload\UploadPayloadBuilder;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManager;
use Magento\Store\Model\StoreManagerInterface;

[, $magentoRoot, $storefrontUrl, $adminHost, $storefrontHttps] = $argv;
require $magentoRoot . '/app/bootstrap.php';

$check = static function (bool $ok, string $message): void {
    echo ($ok ? 'OK: ' : '::error::') . $message . "\n";
    if (!$ok) {
        exit(1);
    }
};

$objectManager = Bootstrap::create(BP, [
    StoreManager::PARAM_RUN_CODE => 'admin',
    // Developer mode, so that IC-020 looks at the base URLs.
    State::PARAM_MODE => State::MODE_DEVELOPER,
] + $_SERVER)->getObjectManager();
$objectManager->get(State::class)->setAreaCode('crontab');

// The precondition, and the reported fault: a store-scope read with no
// store code answers with the admin domain here.
$currentStoreId = (int) $objectManager->get(StoreManagerInterface::class)->getStore()->getId();
$check($currentStoreId === 0, "the admin store is current (store ID {$currentStoreId})");
$unscoped = (string) $objectManager->get(ScopeConfigInterface::class)
    ->getValue('web/secure/base_url', ScopeInterface::SCOPE_STORE);
$check(str_contains($unscoped, $adminHost), "a read without a store code returns the admin domain ({$unscoped})");

$findings = $objectManager->get(CheckRegistry::class)->runAll();
echo 'Finding IDs: ' . implode(' ', array_column($findings, 'id')) . "\n";
$config = $objectManager->get(ScopeConfigInterface::class);
foreach ([['default', null], ['websites', 1], ['stores', 0], ['stores', 1]] as [$scope, $scopeId]) {
    echo "web/secure/use_in_frontend at {$scope}/" . ($scopeId ?? 0) . ': '
        . var_export($config->getValue('web/secure/use_in_frontend', $scope, $scopeId), true) . "\n";
}
$check(
    !in_array('IC-020', array_column($findings, 'id'), true),
    'IC-020 judged the storefront, a `.test` host it exempts, not the admin domain'
);

// IC-021: the storefront is plain HTTP; the custom admin URL is HTTPS.
$byId = array_column($findings, 'evidence', 'id');
$check(
    ($byId['IC-021']['unsecure_base_url_scheme'] ?? null) === parse_url($storefrontUrl, PHP_URL_SCHEME),
    'IC-021 judged the storefront base URLs'
);
// IC-022: the storefront's own setting decides, whatever the default is.
$reported = in_array('HTTPS not enforced for the storefront', array_column($findings, 'title'), true);
$check(
    $reported === ($storefrontHttps === 'off'),
    "storefront HTTPS is {$storefrontHttps}: IC-022 " . ($reported ? 'reports it' : 'does not report it')
);

$probedUrl = $objectManager->get(CspProbeRunner::class)->probe()->probedUrl;
$check(rtrim($probedUrl, '/') === $storefrontUrl, "the CSP probe targets the storefront ({$probedUrl})");

$payload = $objectManager->get(UploadPayloadBuilder::class)->build($findings);
$check($payload['store']['base_url'] === $storefrontUrl, "store.base_url is {$payload['store']['base_url']}");
$check(
    !str_contains(json_encode($payload, JSON_THROW_ON_ERROR), $adminHost),
    'the admin domain appears nowhere in the payload (' . count($findings) . ' findings)'
);
