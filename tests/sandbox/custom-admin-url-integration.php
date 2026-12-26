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
 *   php custom-admin-url-integration.php <magento-root> <storefront-url> <admin-host>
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

[, $magentoRoot, $storefrontUrl, $adminHost] = $argv;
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
$check(
    !in_array('IC-020', array_column($findings, 'id'), true),
    'IC-020 judged the storefront, a `.test` host it exempts, not the admin domain'
);

$probedUrl = $objectManager->get(CspProbeRunner::class)->probe()->probedUrl;
$check(rtrim($probedUrl, '/') === $storefrontUrl, "the CSP probe targets the storefront ({$probedUrl})");

$payload = $objectManager->get(UploadPayloadBuilder::class)->build($findings);
$check($payload['store']['base_url'] === $storefrontUrl, "store.base_url is {$payload['store']['base_url']}");
$check(
    !str_contains(json_encode($payload, JSON_THROW_ON_ERROR), $adminHost),
    'the admin domain appears nowhere in the payload (' . count($findings) . ' findings)'
);
