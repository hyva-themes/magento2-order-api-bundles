<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Magento\Framework\App\Area;
use Magento\Store\Model\App\Emulation;

/**
 * Runs work in the environment a storefront request of the store view has: its store, locale and configuration.
 *
 * Core reads a bundle's option titles in the current store. At checkout that is the order's store view. An order
 * API call runs in the store of the call, which may be another store view.
 */
class StorefrontEnvironment
{
    /**
     * @param Emulation $emulation an instance of its own (di.xml), so this never ends an emulation someone
     *     else started
     */
    public function __construct(
        private readonly Emulation $emulation,
    ) {
    }

    /**
     * Runs the work as a storefront request of the store view, and puts the environment back after it, also when
     * starting the emulation throws: core changes the environment a step at a time, so it may have changed part
     * of it. A store id of 0 names no store view, and the work runs in the environment of the call.
     *
     * @return mixed what the work returns
     */
    public function run(int $storeId, callable $work): mixed
    {
        if ($storeId <= 0) {
            return $work();
        }
        try {
            $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
            return $work();
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }
}
