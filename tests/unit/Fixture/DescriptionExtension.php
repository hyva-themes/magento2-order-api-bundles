<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Fixture;

/**
 * Stands in for the order item extension Magento generates once the module's
 * attributes are declared: the six getters, nothing else.
 */
class DescriptionExtension
{
    /**
     * @param array<string, mixed> $values by attribute code
     */
    public function __construct(private readonly array $values = [])
    {
    }

    public function getBundlePriceType(): ?string
    {
        return $this->values['bundle_price_type'] ?? null;
    }

    public function getBundleShipmentType(): ?string
    {
        return $this->values['bundle_shipment_type'] ?? null;
    }

    public function getBundleOptionId(): ?int
    {
        return $this->values['bundle_option_id'] ?? null;
    }

    public function getBundleOptionTitle(): ?string
    {
        return $this->values['bundle_option_title'] ?? null;
    }

    public function getBundleSelectionId(): ?int
    {
        return $this->values['bundle_selection_id'] ?? null;
    }

    public function getBundleSelectionPrice(): ?float
    {
        return $this->values['bundle_selection_price'] ?? null;
    }
}
