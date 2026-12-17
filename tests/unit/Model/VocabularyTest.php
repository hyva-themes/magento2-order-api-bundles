<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Model\BundlePriceType;
use Hyva\OrderApiBundles\Model\BundleShipmentType;
use Hyva\OrderApiBundles\Model\DescriptionAttribute;
use Hyva\OrderApiBundles\Model\RefusalReason;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The wire values are a contract with every client: changing one breaks orders that are already
 * queued somewhere. These tests freeze them.
 */
class VocabularyTest extends TestCase
{
    #[Test]
    public function theDescriptionAttributesKeepTheirCodesAndTheirRows(): void
    {
        self::assertSame(
            ['bundle_price_type', 'bundle_shipment_type', 'bundle_option_id', 'bundle_option_title', 'bundle_selection_id', 'bundle_selection_price'],
            array_map(static fn (DescriptionAttribute $attribute): string => $attribute->value, DescriptionAttribute::cases()),
        );
        self::assertSame(
            [true, true, false, false, false, false],
            array_map(static fn (DescriptionAttribute $attribute): bool => $attribute->isOnBundleRow(), DescriptionAttribute::cases()),
        );
    }

    #[Test]
    public function eachAttributeNamesTheGetterMagentoGeneratesForIt(): void
    {
        self::assertSame('getBundlePriceType', DescriptionAttribute::PriceType->getter());
        self::assertSame('getBundleSelectionPrice', DescriptionAttribute::SelectionPrice->getter());
    }

    #[Test]
    public function thePriceTypesKeepTheirValuesAndMapToMagentosProductCalculations(): void
    {
        self::assertSame(['dynamic', 'fixed'], array_map(static fn (BundlePriceType $type): string => $type->value, BundlePriceType::cases()));
        self::assertSame(0, BundlePriceType::Dynamic->productCalculations());
        self::assertSame(1, BundlePriceType::Fixed->productCalculations());
    }

    #[Test]
    public function theShipmentTypesKeepTheirValuesAndMapToMagentosShipmentTypes(): void
    {
        self::assertSame(['together', 'separately'], array_map(static fn (BundleShipmentType $type): string => $type->value, BundleShipmentType::cases()));
        self::assertSame(0, BundleShipmentType::Together->shipmentType());
        self::assertSame(1, BundleShipmentType::Separately->shipmentType());
    }

    #[Test]
    public function eachTypeIsFoundBackFromWhatMagentoStoresAndTheProductSays(): void
    {
        self::assertSame(
            [BundlePriceType::Dynamic, BundlePriceType::Fixed, null, null],
            array_map([BundlePriceType::class, 'fromProductCalculations'], [0, '1', 2, null]),
        );
        self::assertSame(
            [BundleShipmentType::Together, BundleShipmentType::Separately, null, null],
            array_map([BundleShipmentType::class, 'fromShipmentType'], ['0', 1, 2, '']),
        );
        self::assertSame([BundlePriceType::Dynamic, BundlePriceType::Fixed], [BundlePriceType::ofProduct(null), BundlePriceType::ofProduct('1')]);
        self::assertSame([BundleShipmentType::Together, BundleShipmentType::Separately], [BundleShipmentType::ofProduct(null), BundleShipmentType::ofProduct('1')]);
    }

    #[Test]
    public function theReadmesTableOfRefusalsNamesEveryReasonCodeAndNoOther(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../../../README.md');
        preg_match('/^\| `reason_code` \| `message` \|\n\|---\|---\|\n((?:\|.*\n)+)/m', $readme, $table);
        preg_match_all('/^\| `([a-z_]+)` \|/m', $table[1] ?? '', $rows);
        $inTheReadme = array_values(array_unique($rows[1]));
        $inTheCode = array_map(static fn (RefusalReason $reason): string => $reason->value, RefusalReason::cases());
        sort($inTheReadme);
        sort($inTheCode);

        self::assertSame($inTheCode, $inTheReadme);
    }
}
