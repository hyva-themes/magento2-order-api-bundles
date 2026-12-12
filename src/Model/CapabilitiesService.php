<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Hyva\OrderApiBundles\Api\CapabilitiesInterface;
use Hyva\OrderApiBundles\Api\Data\CapabilitiesInterface as Capabilities;
use Hyva\OrderApiBundles\Model\Data\CapabilitiesFactory;

class CapabilitiesService implements CapabilitiesInterface
{
    public function __construct(
        private readonly CapabilitiesFactory $capabilitiesFactory,
        private readonly PackageVersion $packageVersion,
        private readonly InventoryCompanion $inventoryCompanion,
    ) {
    }

    public function get(): Capabilities
    {
        return $this->capabilitiesFactory->create([
            'version' => $this->packageVersion->get(),
            'attributes' => array_map(static fn (DescriptionAttribute $attribute): string => $attribute->value, DescriptionAttribute::cases()),
            'companionOk' => $this->inventoryCompanion->isRecentEnough(),
        ]);
    }
}
