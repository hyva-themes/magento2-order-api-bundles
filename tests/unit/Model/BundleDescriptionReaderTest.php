<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Model\BundleDescriptionReader;
use Hyva\OrderApiBundles\Model\BundlePriceType;
use Hyva\OrderApiBundles\Model\BundleShipmentType;
use Hyva\OrderApiBundles\Test\Unit\Fixture\Rows;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A bundle is described in full or not at all.
 */
class BundleDescriptionReaderTest extends TestCase
{
    #[Test]
    public function aBundleWithNoDescriptionReadsAsUndescribed(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        self::assertNull((new BundleDescriptionReader())->read($bundle, [$lamp]));
    }

    #[Test]
    public function aBundleRowWithOnlyTheTypesTheOrderReadReturnsReadsAsUndescribed(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]]], Rows::bundleDescription('fixed', 'separately'));
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        self::assertNull((new BundleDescriptionReader())->read($bundle, [$lamp]));
    }

    #[Test]
    public function aFullDescriptionIsReadAsSent(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]]], Rows::bundleDescription('fixed', 'separately'));
        $lamp = Rows::component('lamp', 40, 2, 0, 'trio', Rows::componentDescription(9, 19, 99.5));

        $description = (new BundleDescriptionReader())->read($bundle, [$lamp]);

        self::assertNotNull($description);
        self::assertSame(BundlePriceType::Fixed, $description->priceType);
        self::assertSame(BundleShipmentType::Separately, $description->shipmentType);
        $said = $description->of($lamp);
        self::assertSame([9, 'Option 9', 19, 99.5], [$said->optionId, $said->optionTitle, $said->selectionId, $said->selectionPrice]);
    }

    #[Test]
    public function aBundleRowMissingATypeIsRefusedNamingIt(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]]], ['bundle_price_type' => 'dynamic']);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100));

        $message = $this->refusal($bundle, [$lamp]);

        self::assertStringContainsString('described in part', $message);
        self::assertStringContainsString('the bundle row "trio": bundle_shipment_type', $message);
    }

    #[Test]
    public function aComponentWithoutItsDescriptionIsRefusedNamingTheLine(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]], [11, [11]]], Rows::bundleDescription());
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100));
        $sconce = Rows::component('sconce', 62, 4, 20, 'trio');

        $message = $this->refusal($bundle, [$lamp, $sconce]);

        self::assertStringContainsString(
            'the line "sconce": bundle_option_id, bundle_option_title, bundle_selection_id, bundle_selection_price',
            $message,
        );
        self::assertStringNotContainsString('"lamp"', $message);
    }

    #[Test]
    public function aBlankOptionTitleCountsAsMissing(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]]], Rows::bundleDescription());
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100, ['bundle_option_title' => '  ']));

        self::assertStringContainsString('the line "lamp": bundle_option_title', $this->refusal($bundle, [$lamp]));
    }

    #[Test]
    public function aComponentDescriptionAloneIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100));

        self::assertStringContainsString(
            'the bundle row "trio": bundle_price_type, bundle_shipment_type',
            $this->refusal($bundle, [$lamp]),
        );
    }

    #[Test]
    public function anUnknownPriceTypeIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]]], Rows::bundleDescription('variable'));
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100));

        self::assertSame(
            'The bundle "trio" states the price type "variable"; send "dynamic" or "fixed".',
            $this->refusal($bundle, [$lamp]),
        );
    }

    #[Test]
    public function anUnknownShipmentTypeIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]]], Rows::bundleDescription('dynamic', 'apart'));
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100));

        self::assertSame(
            'The bundle "trio" states the shipment type "apart"; send "together" or "separately".',
            $this->refusal($bundle, [$lamp]),
        );
    }

    #[Test]
    public function anIdOfZeroOrANegativePriceIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]]], Rows::bundleDescription());
        $zero = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(0, 9, 100));
        $negative = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, -1));

        self::assertStringContainsString('ids must be above 0', $this->refusal($bundle, [$zero]));
        self::assertStringContainsString('the price not below 0', $this->refusal($bundle, [$negative]));
    }

    /**
     * @param \Magento\Sales\Model\Order\Item[] $components
     */
    private function refusal(\Magento\Sales\Model\Order\Item $bundle, array $components): string
    {
        try {
            (new BundleDescriptionReader())->read($bundle, $components);
        } catch (LocalizedException $e) {
            return $e->getMessage();
        }
        self::fail('the description was not refused');
    }
}
