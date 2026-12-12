<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model\Data;

/**
 * The shape of the factory Magento generates for the capabilities on demand.
 * Outside a store it does not exist, so the unit tests load this one to mock.
 */
class CapabilitiesFactory
{
    public function create(array $data = []): Capabilities
    {
        return new Capabilities($data['version'] ?? '', $data['attributes'] ?? [], $data['companionOk'] ?? true);
    }
}
