<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model\Data;

use Hyva\OrderApiBundles\Api\Data\CapabilitiesInterface;

class Capabilities implements CapabilitiesInterface
{
    /**
     * @param string[] $attributes
     */
    public function __construct(
        private readonly string $version,
        private readonly array $attributes,
        private readonly bool $companionOk,
    ) {
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function getCompanionOk(): bool
    {
        return $this->companionOk;
    }
}
