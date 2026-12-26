<?php

/**
 * IronCart_Scan — IC-010: admin URL frontname.
 *
 * Flags the admin URL frontname when left at the Magento default (`admin`),
 * which makes the backend trivially discoverable for credential-stuffing and
 * brute-force traffic. A custom frontname is reported as an informational
 * finding without its value: evidence is uploaded with `--upload` and shown
 * in shared reports, and base URL plus frontname is the admin login address.
 *
 * Resolves the frontname the way Magento does in
 * `Magento\Backend\App\Area\FrontNameResolver::getFrontName()` (identical in
 * 2.4.4 through 2.4.7):
 *
 *   1. `admin/url/use_custom_path` on  -> `admin/url/custom_path`
 *      (Stores > Configuration > Advanced > Admin > Admin Base URL).
 *   2. otherwise -> `backend/frontName` from the deployment configuration
 *      (`app/etc/env.php`), the value `setup:install` generates and
 *      `setup:config:set --backend-frontname` writes.
 *
 * Read-only: `ScopeConfigInterface` and `DeploymentConfig`. No raw SQL, no
 * DB writes.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\Admin;

use IronCart\Scan\Check\CheckInterface;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Throwable;

/**
 * IC-010: admin URL frontname posture.
 */
class AdminUrlFrontnameCheck implements CheckInterface
{
    public const ID = 'IC-010';

    /**
     * The frontname this check treats as the well-known default.
     */
    public const DEFAULT_FRONTNAME = 'admin';

    public const CONFIG_PATH = 'admin/url/custom_path';
    public const USE_CUSTOM_PATH = 'admin/url/use_custom_path';

    /**
     * Deployment-config key for the installed admin frontname. Mirrors
     * `Magento\Backend\Setup\ConfigOptionsList::CONFIG_PATH_BACKEND_FRONTNAME`;
     * hard-coded to keep this class free of a `Magento_Backend` import.
     */
    public const DEPLOYMENT_CONFIG_PATH = 'backend/frontName';

    public const SOURCE_CUSTOM_PATH = 'admin/url/custom_path';
    public const SOURCE_ENV_PHP = 'env.php backend/frontName';

    private const REMEDIATION_URL = 'https://ironcart.dev/docs/checks/IC-010';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly DeploymentConfig $deploymentConfig,
    ) {
    }

    public function run(): array
    {
        $useCustom = (bool) $this->scopeConfig->getValue(self::USE_CUSTOM_PATH);

        if ($useCustom) {
            $frontname = $this->scopeConfig->getValue(self::CONFIG_PATH);
            $source = self::SOURCE_CUSTOM_PATH;
        } else {
            $frontname = $this->deploymentFrontname();
            $source = self::SOURCE_ENV_PHP;
        }

        if (!is_string($frontname) || trim($frontname) === '') {
            // Nothing usable in the place Magento would read from. Guessing
            // "admin" here is how this check used to flag every store that
            // sets its frontname in env.php, so report it as not checked.
            return [[
                'id' => self::ID,
                'title' => 'Admin URL frontname not checked (no frontname configured where Magento reads it)',
                'severity' => Severity::INFO,
                'evidence' => [
                    'status' => 'frontname_unavailable',
                    'source' => $source,
                ],
                'remediation_url' => self::REMEDIATION_URL,
            ]];
        }

        $frontname = trim($frontname);
        $isDefault = ($frontname === self::DEFAULT_FRONTNAME);

        $evidence = [
            'is_default' => $isDefault,
            'source' => $source,
        ];
        if ($isDefault) {
            // Only the well-known default is ever recorded. A customised
            // frontname must not appear anywhere in the finding.
            $evidence = ['frontname' => self::DEFAULT_FRONTNAME] + $evidence;
        }

        return [[
            'id' => self::ID,
            'title' => $isDefault
                ? 'Admin URL frontname is the default ("admin")'
                : 'Admin URL frontname is customised',
            'severity' => $isDefault ? Severity::HIGH : Severity::INFO,
            'evidence' => $evidence,
            'remediation_url' => self::REMEDIATION_URL,
        ]];
    }

    /**
     * Read `backend/frontName` from the deployment configuration. A broken
     * or unreadable `env.php` yields null rather than aborting the scan.
     */
    private function deploymentFrontname(): mixed
    {
        try {
            return $this->deploymentConfig->get(self::DEPLOYMENT_CONFIG_PATH);
        } catch (Throwable) {
            return null;
        }
    }
}
