<?php

/**
 * IronCart_Scan — IC-921: GraphQL introspection enabled in production.
 *
 * Magento exposes a single `/graphql` endpoint that PWA Studio storefronts
 * (and any other headless client) drive. Unless introspection is switched
 * off, every unauthenticated visitor can enumerate the full GraphQL schema
 * with `__schema` / `__type` queries — including custom merchant-installed
 * extensions — which materially lowers the cost of finding insecure queries
 * downstream.
 *
 * Where the switch lives. It is not a `core_config_data` path and has no
 * Admin field. `Magento\Framework\GraphQl\Query\IntrospectionConfiguration`
 * (identical in Magento 2.4.4 through 2.4.7) reads the key
 * `graphql/disable_introspection` from the deployment configuration, that
 * is `app/etc/env.php`:
 *
 *     'graphql' => ['disable_introspection' => true],
 *
 * and casts it to bool. The key is absent by default, so introspection is
 * on by default.
 *
 * Read-only:
 *
 *   - Reads the key via `DeploymentConfig`, as Magento does.
 *   - Reads `MAGE_MODE` via `State::getMode()`.
 *
 * Only runs when the {@see PwaStudioDetector} reports PWA Studio is
 * present; Luma / Hyvä stores typically scope this differently (they
 * may rely on introspection in dev tooling that isn't exposed
 * publicly), so we don't claim coverage outside the PWA pack.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\PwaStudio;

use IronCart\Scan\Check\CheckInterface;
use IronCart\Scan\Check\Finding;
use IronCart\Scan\Check\Runtime\MagentoModeReader;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\State;
use Throwable;

/**
 * IC-921 — GraphQL introspection allowed in production.
 */
class GraphQlIntrospectionCheck implements CheckInterface
{
    public const ID = 'IC-921';

    public const REMEDIATION_URL = 'https://ironcart.dev/docs/checks/IC-921';

    /**
     * Deployment-config (`app/etc/env.php`) key Magento reads. A truthy
     * value disables introspection; absent or falsy leaves it on.
     */
    public const CONFIG_DISABLE_INTROSPECTION = 'graphql/disable_introspection';

    public const CONFIG_SOURCE = 'app/etc/env.php';

    public function __construct(
        private readonly PwaStudioDetector $detector,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly MagentoModeReader $modeReader
    ) {
    }

    public function run(): array
    {
        if (!$this->detector->isDetected()) {
            return [];
        }

        $mode = $this->modeReader->mode();
        if ($mode !== State::MODE_PRODUCTION) {
            // Introspection is fine (and arguably desirable) in
            // developer / default modes — the risk is only the
            // public production endpoint.
            return [];
        }

        try {
            $rawValue = $this->deploymentConfig->get(self::CONFIG_DISABLE_INTROSPECTION);
        } catch (Throwable $e) {
            return [
                Finding::make(
                    id: self::ID,
                    title: 'GraphQL introspection not checked (deployment configuration could not be read)',
                    severity: Severity::INFO,
                    evidence: [
                        'status' => 'deployment_config_unavailable',
                        'config_path' => self::CONFIG_DISABLE_INTROSPECTION,
                        'config_source' => self::CONFIG_SOURCE,
                        'error' => get_class($e),
                    ],
                    remediationUrl: self::REMEDIATION_URL
                ),
            ];
        }

        // Same test as IntrospectionConfiguration::isIntrospectionDisabled().
        if ((bool) $rawValue) {
            return [];
        }

        return [
            Finding::make(
                id: self::ID,
                title: 'GraphQL introspection enabled while MAGE_MODE=production',
                severity: Severity::MEDIUM,
                evidence: [
                    'mage_mode' => $mode,
                    'config_path' => self::CONFIG_DISABLE_INTROSPECTION,
                    'config_source' => self::CONFIG_SOURCE,
                    'config_value' => is_scalar($rawValue) ? $rawValue : null,
                ],
                remediationUrl: self::REMEDIATION_URL
            ),
        ];
    }
}
