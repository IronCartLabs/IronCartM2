<?php

/**
 * Unit-test stub of Magento\Framework\App\DeploymentConfig (#240).
 *
 * Declares only the surface the unit tests and the code under test use,
 * with Magento's signatures. Loaded by Test/Unit/bootstrap.php only when
 * the real class is not installed. Not shipped (export-ignore).
 */

declare(strict_types=1);

namespace Magento\Framework\App;

class DeploymentConfig
{
    /**
     * @param string|null $key
     * @param mixed $defaultValue
     * @return mixed
     */
    public function get($key = null, $defaultValue = null)
    {
        throw new \LogicException('Stub: mock get() in the test.');
    }
}
