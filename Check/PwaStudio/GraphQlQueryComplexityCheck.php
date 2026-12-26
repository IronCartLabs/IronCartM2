<?php

/**
 * IronCart_Scan — IC-922: GraphQL query depth / complexity limits.
 *
 * Magento's GraphQL stack has two limits that are the primary defence
 * against expensive nested queries used in CPU-DoS patterns against PWA
 * Studio storefronts: a maximum query depth and a maximum query complexity.
 * Either one switched off, or raised absurdly high (e.g. `100000`), lets a
 * single unauthenticated `/graphql` POST consume disproportionate server
 * time.
 *
 * Where the limits live. They are not config paths: there is no
 * `graphql/validation/maximum_query_depth` or `..._complexity` in Magento
 * 2.4.4 through 2.4.9. They are constructor arguments of
 * `Magento\Framework\GraphQl\Query\QueryComplexityLimiter`, set in
 * `Magento_GraphQl`'s `etc/di.xml`:
 *
 *     <argument name="queryDepth" xsi:type="number">20</argument>
 *     <argument name="queryComplexity" xsi:type="number">300</argument>
 *
 * That is 2.4.4 through 2.4.7. From 2.4.8 the shipped complexity is 1000;
 * the depth is still 20. A stock install therefore always enforces the
 * values of its version. The only way to change them is a `di.xml` in
 * another module, and that is what this check looks for: it asks the object
 * manager configuration for the merged arguments of that type and compares
 * them with the values shipped in the running Magento version.
 *
 * When the version is unknown (Magento returns `UNKNOWN`, or a Git install
 * has a branch name), the higher complexity default applies. A limit from
 * 301 to 1000 then goes unreported, which is better than flagging a stock
 * 2.4.8 store.
 *
 * Zero is not the same for both. A depth of `0` switches the depth rule off
 * (`QuerySecurityRule::DISABLED` in webonyx/graphql-php), so it is reported
 * as disabled. A complexity of `0` does the opposite: Magento's own field
 * count pre-check (`QueryComplexityLimiter::validateFieldCount()`) then
 * rejects every query. That is a broken endpoint, not an exposed one, and
 * is not reported.
 *
 * The merged arguments come back in one of two shapes, depending on whether
 * DI is compiled: the literal value (`20`), or the compiled form
 * (`['_v_' => 20]`, see `ObjectManager\Factory\Compiled`). Both are read.
 * Anything else is reported as "not checked" at `info` rather than guessed.
 *
 * Read-only. Only runs when {@see PwaStudioDetector} reports PWA
 * Studio is present — the same posture is theoretically interesting
 * on Luma/Hyvä stores but those storefronts don't lean on `/graphql`
 * the same way and we'd rather not false-positive there.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\PwaStudio;

use IronCart\Scan\Check\CheckInterface;
use IronCart\Scan\Check\Finding;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\ObjectManager\ConfigInterface;
use Throwable;

/**
 * IC-922 — GraphQL query depth / complexity limits disabled or too high.
 */
class GraphQlQueryComplexityCheck implements CheckInterface
{
    public const ID = 'IC-922';

    public const REMEDIATION_URL = 'https://ironcart.dev/docs/checks/IC-922';

    /**
     * FQCN of the class that carries the limits. Kept as a string: only
     * its DI arguments are read, the class itself is never loaded.
     */
    public const LIMITER_TYPE = 'Magento\\Framework\\GraphQl\\Query\\QueryComplexityLimiter';

    public const ARGUMENT_DEPTH = 'queryDepth';
    public const ARGUMENT_COMPLEXITY = 'queryComplexity';

    /**
     * Safe ceilings — anything above these we flag. They are the values
     * `Magento_GraphQl` ships; tightening them further is a merchant
     * decision, not the scanner's call.
     */
    public const SAFE_DEPTH_CEILING = 20;
    public const SAFE_COMPLEXITY_CEILING = 1000;
    public const SAFE_COMPLEXITY_CEILING_BEFORE_2_4_8 = 300;

    /**
     * First version that ships a complexity of 1000 (2.4.8-beta1 still has
     * 300).
     */
    private const COMPLEXITY_RAISED_IN = '2.4.8-beta2';

    public function __construct(
        private readonly PwaStudioDetector $detector,
        private readonly ConfigInterface $diConfig,
        private readonly ProductMetadataInterface $productMetadata
    ) {
    }

    public function run(): array
    {
        if (!$this->detector->isDetected()) {
            return [];
        }

        try {
            $arguments = $this->diConfig->getArguments(self::LIMITER_TYPE);
        } catch (Throwable) {
            $arguments = null;
        }

        $depth = $this->limit($arguments, self::ARGUMENT_DEPTH);
        $complexity = $this->limit($arguments, self::ARGUMENT_COMPLEXITY);

        if ($depth === null || $complexity === null) {
            return [
                Finding::make(
                    id: self::ID,
                    title: 'GraphQL query depth / complexity limits not checked (DI arguments could not be read)',
                    severity: Severity::INFO,
                    evidence: [
                        'status' => 'limits_unreadable',
                        'di_type' => self::LIMITER_TYPE,
                        'unreadable_arguments' => array_values(array_filter([
                            $depth === null ? self::ARGUMENT_DEPTH : null,
                            $complexity === null ? self::ARGUMENT_COMPLEXITY : null,
                        ])),
                    ],
                    remediationUrl: self::REMEDIATION_URL
                ),
            ];
        }

        $gaps = [];
        if ($depth <= 0) {
            $gaps[] = $this->gap(self::ARGUMENT_DEPTH, $depth, self::SAFE_DEPTH_CEILING, 'disabled');
        } elseif ($depth > self::SAFE_DEPTH_CEILING) {
            $gaps[] = $this->gap(self::ARGUMENT_DEPTH, $depth, self::SAFE_DEPTH_CEILING, 'above_ceiling');
        }
        $complexityCeiling = $this->complexityCeiling();
        if ($complexity > $complexityCeiling) {
            $gaps[] = $this->gap(self::ARGUMENT_COMPLEXITY, $complexity, $complexityCeiling, 'above_ceiling');
        }

        if ($gaps === []) {
            return [];
        }

        return [
            Finding::make(
                id: self::ID,
                title: sprintf('%d GraphQL query limit(s) disabled or too high', count($gaps)),
                severity: Severity::MEDIUM,
                evidence: [
                    'di_type' => self::LIMITER_TYPE,
                    'gaps' => $gaps,
                ],
                remediationUrl: self::REMEDIATION_URL
            ),
        ];
    }

    /**
     * Complexity limit shipped in the running Magento version. Anything that
     * is not a 2.x.y version number counts as unknown and gets the higher
     * default.
     */
    private function complexityCeiling(): int
    {
        $version = (string) $this->productMetadata->getVersion();
        $isOlder = preg_match('/^2\.\d+\.\d/', $version) === 1
            && version_compare($version, self::COMPLEXITY_RAISED_IN, '<');

        return $isOlder ? self::SAFE_COMPLEXITY_CEILING_BEFORE_2_4_8 : self::SAFE_COMPLEXITY_CEILING;
    }

    /**
     * Evidence row for one limit that falls short.
     *
     * @return array{di_argument:string, observed:int, ceiling:int, reason:string}
     */
    private function gap(string $argument, int $observed, int $ceiling, string $reason): array
    {
        return [
            'di_argument' => $argument,
            'observed' => $observed,
            'ceiling' => $ceiling,
            'reason' => $reason,
        ];
    }

    /**
     * Pull one integer limit out of the merged DI arguments, accepting the
     * runtime shape (literal) and the compiled shape (`['_v_' => literal]`).
     * Returns null when the argument is missing or in any other shape.
     */
    private function limit(mixed $arguments, string $name): ?int
    {
        if (!is_array($arguments) || !array_key_exists($name, $arguments)) {
            return null;
        }

        $value = $arguments[$name];
        if (is_array($value)) {
            if (!array_key_exists('_v_', $value)) {
                return null;
            }
            $value = $value['_v_'];
        }

        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }
}
