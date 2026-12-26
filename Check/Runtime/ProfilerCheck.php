<?php

/**
 * IronCart_Scan — IC-024 profiler check.
 *
 * Flags the built-in Magento profiler being enabled in production. The
 * profiler emits per-block timing into response headers/markup and can leak
 * internal class names to anonymous visitors.
 *
 * How Magento switches the profiler on (`app/bootstrap.php`, same logic in
 * 2.4.4 through 2.4.7): a non-empty `MAGE_PROFILER` server variable, or the
 * flag file `var/profiler.flag` that `bin/magento dev:profiler:enable`
 * writes. The file switches it on by existing, whatever it contains. The
 * `dev/debug/profiler` config value this check used to read is a default in
 * `Magento_Store` that no code reads.
 *
 * Limit: the scan runs from the CLI, so it sees `MAGE_PROFILER` only when it
 * is set in the environment the scan runs in. A value set for the web server
 * alone (`SetEnv`, `fastcgi_param`) is not visible here. The flag file is.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\Runtime;

use IronCart\Scan\Check\CheckInterface;
use IronCart\Scan\Check\Filesystem\MagentoRoot;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\State;

/**
 * IC-024 — the profiler must be off in production.
 */
class ProfilerCheck implements CheckInterface
{
    public const ID = 'IC-024';

    /**
     * Flag file relative to the Magento root. Mirrors
     * `Magento\Developer\Console\Command\ProfilerEnableCommand::PROFILER_FLAG_FILE`.
     */
    public const FLAG_FILE = 'var/profiler.flag';

    public const SERVER_VARIABLE = 'MAGE_PROFILER';

    private const TITLE = 'Magento profiler enabled in production';
    private const REMEDIATION_URL = 'https://ironcart.dev/docs/checks/IC-024';

    /**
     * @param MagentoModeReader         $modeReader
     * @param MagentoRoot               $root
     * @param array<string, mixed>|null $server Test seam; production leaves null and `$_SERVER` is read.
     */
    public function __construct(
        private readonly MagentoModeReader $modeReader,
        private readonly MagentoRoot $root,
        private readonly ?array $server = null
    ) {
    }

    /**
     * @inheritDoc
     */
    public function run(): array
    {
        if ($this->modeReader->mode() !== State::MODE_PRODUCTION) {
            return [];
        }

        $flagFile = is_file($this->root->join(self::FLAG_FILE));
        $serverVariable = !empty(($this->server ?? $_SERVER)[self::SERVER_VARIABLE]);

        if (!$flagFile && !$serverVariable) {
            return [];
        }

        return [[
            'id' => self::ID,
            'title' => self::TITLE,
            'severity' => Severity::MEDIUM,
            'evidence' => [
                self::FLAG_FILE => $flagFile,
                self::SERVER_VARIABLE => $serverVariable,
                'mage_mode' => State::MODE_PRODUCTION,
            ],
            'remediation_url' => self::REMEDIATION_URL,
        ]];
    }
}
