<?php

/**
 * IronCart_Scan — installed module version.
 *
 * The upload path (`source`, `store.module_version` and the User-Agent)
 * used to take its version from a string literal in `etc/di.xml`, which
 * stayed at `1.2.0` from v1.2.0 to v1.6.3 (IronCartLabs/IronCartM2#243).
 * It now reads the version Magento itself loaded from `etc/module.xml`
 * (`setup_version`), the same source the CVE cross-reference and the CSP
 * probe already use for their User-Agent.
 *
 * `etc/module.xml` is kept equal to `extra.module-version` in
 * `composer.json` by {@see \IronCart\Scan\Test\Unit\Model\ModuleVersionTest}.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Model;

use Magento\Framework\Module\ModuleListInterface;

/**
 * Reads the installed IronCart_Scan version from Magento's module list.
 */
class ModuleVersion
{
    public const MODULE_NAME = 'IronCart_Scan';

    /**
     * Reported when the module list carries no version, which should only
     * happen on a broken deploy. Never a plausible release number.
     */
    public const UNKNOWN = '0.0.0';

    public function __construct(private readonly ModuleListInterface $moduleList)
    {
    }

    /**
     * The `setup_version` of IronCart_Scan, or {@see self::UNKNOWN}.
     */
    public function get(): string
    {
        $module = $this->moduleList->getOne(self::MODULE_NAME);
        $version = is_array($module) && isset($module['setup_version'])
            ? (string) $module['setup_version']
            : '';

        return $version !== '' ? $version : self::UNKNOWN;
    }
}
