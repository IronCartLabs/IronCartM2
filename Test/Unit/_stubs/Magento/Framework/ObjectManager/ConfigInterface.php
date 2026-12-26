<?php

/**
 * Unit-test stub of Magento\Framework\ObjectManager\ConfigInterface (#240).
 *
 * Declares only the surface the unit tests and the code under test use,
 * with Magento's signatures. Loaded by Test/Unit/bootstrap.php only when
 * the real class is not installed. Not shipped (export-ignore).
 */

declare(strict_types=1);

namespace Magento\Framework\ObjectManager;

interface ConfigInterface
{
    /**
     * @param string $type
     * @return array<string, mixed>|null
     */
    public function getArguments($type);
}
