<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Api\Data;

interface CapabilitiesInterface
{
    /**
     * The package's version as Composer installed it ("0.1.2", or "dev-main" for a branch install); "unknown" outside Composer.
     * @return string
     */
    public function getVersion(): string;

    /**
     * The order-item extension attributes of a bundle description, every one of which a described bundle sends.
     * @return string[]
     */
    public function getAttributes(): array;

    /**
     * False when the Inventory companion of the stock registration package is installed and older than 0.1.2, or its version cannot be read; true otherwise.
     * @return bool
     */
    public function getCompanionOk(): bool;
}
