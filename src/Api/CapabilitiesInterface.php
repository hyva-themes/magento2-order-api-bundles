<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Api;

use Hyva\OrderApiBundles\Api\Data\CapabilitiesInterface as Capabilities;

/**
 * GET /V1/order-api/bundles
 */
interface CapabilitiesInterface
{
    /**
     * What this store accepts for a bundle posted through the order API.
     * @return \Hyva\OrderApiBundles\Api\Data\CapabilitiesInterface
     */
    public function get(): Capabilities;
}
