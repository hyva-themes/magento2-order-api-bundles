<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Model\BundlePriceType;
use Hyva\OrderApiBundles\Model\BundleShipmentType;
use Hyva\OrderApiBundles\Model\DescriptionAttribute;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The wire values are a contract with every client: changing one breaks orders that are already
 * queued somewhere. These tests freeze them.
 */
class VocabularyTest extends TestCase
{
    #[Test]
    public function the_description_attributes_keep_their_codes_and_their_rows(): void
    {
        self::assertSame(
            ['bundle_price_type', 'bundle_shipment_type', 'bundle_option_id', 'bundle_option_title', 'bundle_selection_id', 'bundle_selection_price'],
            array_map(static fn (DescriptionAttribute $attribute): string => $attribute->value, DescriptionAttribute::cases()),
        );
        self::assertSame([DescriptionAttribute::PriceType, DescriptionAttribute::ShipmentType], DescriptionAttribute::onBundleRow());
        self::assertCount(4, DescriptionAttribute::onComponent());
    }

    #[Test]
    public function each_attribute_names_the_getter_magento_generates_for_it(): void
    {
        self::assertSame('getBundlePriceType', DescriptionAttribute::PriceType->getter());
        self::assertSame('getBundleSelectionPrice', DescriptionAttribute::SelectionPrice->getter());
    }

    #[Test]
    public function the_price_types_keep_their_values_and_map_to_magentos_calculations(): void
    {
        self::assertSame(['dynamic', 'fixed'], array_map(static fn (BundlePriceType $type): string => $type->value, BundlePriceType::cases()));
        self::assertSame(0, BundlePriceType::Dynamic->productCalculations());
        self::assertSame(1, BundlePriceType::Fixed->productCalculations());
        self::assertSame(BundlePriceType::Dynamic, BundlePriceType::fromCatalog(0));
        self::assertSame(BundlePriceType::Fixed, BundlePriceType::fromCatalog(1));
    }

    #[Test]
    public function the_shipment_types_keep_their_values_and_map_to_magentos_shipment_types(): void
    {
        self::assertSame(['together', 'separately'], array_map(static fn (BundleShipmentType $type): string => $type->value, BundleShipmentType::cases()));
        self::assertSame(0, BundleShipmentType::Together->shipmentType());
        self::assertSame(1, BundleShipmentType::Separately->shipmentType());
        self::assertSame(BundleShipmentType::Together, BundleShipmentType::fromCatalog(0));
        self::assertSame(BundleShipmentType::Separately, BundleShipmentType::fromCatalog(1));
    }
}
