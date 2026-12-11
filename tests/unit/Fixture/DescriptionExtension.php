<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Fixture;

/**
 * Stands in for the order item extension Magento generates once the module's
 * attributes are declared: the six getters, and the setters of the two the
 * order read fills. The values are keyed by attribute code.
 */
class DescriptionExtension
{
    public function __construct(private array $values = [])
    {
    }

    public function getBundlePriceType(): ?string
    {
        return $this->values['bundle_price_type'] ?? null;
    }

    public function setBundlePriceType(string $priceType): self
    {
        $this->values['bundle_price_type'] = $priceType;
        return $this;
    }

    public function getBundleShipmentType(): ?string
    {
        return $this->values['bundle_shipment_type'] ?? null;
    }

    public function setBundleShipmentType(string $shipmentType): self
    {
        $this->values['bundle_shipment_type'] = $shipmentType;
        return $this;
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
