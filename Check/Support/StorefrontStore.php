<?php

/**
 * IronCart_Scan — the store a scan describes.
 *
 * A store-scope config read with no store code answers for Magento's
 * current store. That is the default store view under `bin/magento`, but
 * the admin store (ID 0) under Magento cron: `CronCommand` sets the run
 * code to `admin`. "Use Custom Admin URL" saves the admin URL as the base
 * URL of store 0, so in a scheduled scan such a read returns the admin
 * domain (#266).
 *
 * This class returns the current store, except that the admin store is
 * replaced by the default store view. A CLI scan therefore describes the
 * same store as before, including one selected with `MAGE_RUN_CODE`, and a
 * scheduled scan describes the store a plain CLI scan does.
 *
 * Default scope is not used: a store whose URL is set per website or store
 * view would be uploaded under another URL than its CLI scans, and the
 * server tells stores apart by that URL.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\Support;

use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use RuntimeException;

/**
 * Resolves the storefront store view, never the admin store.
 */
class StorefrontStore
{
    public function __construct(private readonly StoreManagerInterface $storeManager)
    {
    }

    /**
     * @throws RuntimeException When the admin store is current and Magento has no default store view.
     */
    public function get(): Store
    {
        $store = $this->storeManager->getStore();
        if ((int) $store->getId() === Store::DEFAULT_STORE_ID) {
            $store = $this->storeManager->getDefaultStoreView();
        }
        if ($store === null) {
            throw new RuntimeException('Magento has no default store view.');
        }

        return $store;
    }
}
