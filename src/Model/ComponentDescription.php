<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

/**
 * What a client says one component of a bundle is.
 */
class ComponentDescription
{
    /**
     * @param string $optionTitle the option's title as the sale showed it
     * @param float $selectionPrice the selection's unit price as the bundle's options list it
     */
    public function __construct(
        public readonly int $optionId,
        public readonly string $optionTitle,
        public readonly int $selectionId,
        public readonly float $selectionPrice,
    ) {
    }
}
