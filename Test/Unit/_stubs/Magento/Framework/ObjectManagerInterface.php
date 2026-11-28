<?php

/**
 * Unit-test stub of Magento\Framework\ObjectManagerInterface (#240).
 *
 * Declares only the surface the unit tests and the code under test use,
 * with Magento's signatures. Loaded by Test/Unit/bootstrap.php only when
 * the real class is not installed. Not shipped (export-ignore).
 */

declare(strict_types=1);

namespace Magento\Framework;

interface ObjectManagerInterface
{
    /**
     * @param string $type
     * @param array<string, mixed> $arguments
     * @return mixed
     */
    public function create($type, array $arguments = []);

    /**
     * @param string $type
     * @return mixed
     */
    public function get($type);
}
