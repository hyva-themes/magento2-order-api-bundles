<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Model\CatalogComponents;
use Hyva\OrderApiBundles\Test\Unit\Fixture\BundleOrderTestCase;
use Hyva\OrderApiBundles\Test\Unit\Fixture\Rows;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A point of sale posts a bundle it has the whole description of as a bundle row with its components, in whole
 * bundles and whole quantities per bundle, with `option_qty` only on an option with one selection. A line with a
 * part sold by measure, or anything it cannot describe, it posts as separate rows without a bundle. Every such
 * order is linked as posted, and the separate rows are left alone.
 */
class RegisterShapesTest extends BundleOrderTestCase
{
    #[Test]
    #[DataProvider('bundlesAsARegisterDescribesThem')]
    public function aDescribedBundleAsARegisterPostsItIsLinked(string $priceType, string $shipmentType): void
    {
        $fixed = $priceType === 'fixed';
        $bundle = Rows::bundle('trio', 170, 3, [[9, [9], 1], [11, [11], 2], [12, [121, 122]]], Rows::bundleDescription($priceType, $shipmentType));
        $bundle->setData('is_virtual', 0);
        $rows = [$bundle];
        $parts = [['lamp', 40, 9, 9, 3, 100.0], ['sconce', 62, 11, 11, 6, 20.0], ['bulb-warm', 70, 12, 121, 3, 5.0], ['bulb-cool', 71, 12, 122, 6, 5.0]];
        foreach ($parts as [$sku, $productId, $optionId, $selectionId, $qty, $price]) {
            $component = Rows::component($sku, $productId, $qty, $fixed ? $price : $price * 0.9, 'trio', Rows::componentDescription($optionId, $selectionId, $price));
            $component->getParentItem()->addData(['product_id' => 170, 'price' => 140]);
            $component->setData('is_virtual', 0);
            $rows[] = $component;
        }
        $measured = $this->measuredLineAsSeparateRows();

        $this->linker($this->catalogNeverRead(), [40 => false, 62 => false, 70 => false, 71 => false])
            ->link($this->order([...$rows, ...$measured], storeId: 1));

        foreach (array_slice($rows, 1) as $component) {
            self::assertSame($bundle, $component->getParentItem(), $component->getSku());
        }
        self::assertSame($fixed ? 1 : 0, $bundle->getProductOptions()['product_calculations']);
        self::assertSame($shipmentType === 'separately' ? 1 : 0, $bundle->getProductOptions()['shipment_type']);
        foreach ($measured as $row) {
            self::assertNull($row->getProductOptions(), $row->getSku() . ' is left as posted');
        }
        self::assertSame([1.5, 0.25], [$measured[0]->getQtyOrdered(), $measured[1]->getQtyOrdered()]);
    }

    public static function bundlesAsARegisterDescribesThem(): array
    {
        return [
            'dynamic, shipped together' => ['dynamic', 'together'],
            'dynamic, shipped separately' => ['dynamic', 'separately'],
            'fixed, shipped together' => ['fixed', 'together'],
            'fixed, shipped separately' => ['fixed', 'separately'],
        ];
    }

    #[Test]
    public function anOrderOfOnlyALineSoldByMeasureIsLeftAlone(): void
    {
        $rows = $this->measuredLineAsSeparateRows();

        $this->linker($this->catalogNeverRead())->link($this->order($rows, storeId: 1));

        foreach ($rows as $row) {
            self::assertNull($row->getProductOptions());
            self::assertNull($row->getParentItem());
        }
    }

    /**
     * The catalog checks of an undescribed bundle, which a described bundle never reaches.
     */
    private function catalogNeverRead(): CatalogComponents
    {
        $catalog = $this->createMock(CatalogComponents::class);
        $catalog->expects(self::never())->method('place');
        return $catalog;
    }

    /**
     * A bundle line with a part sold by measure, as the register posts it: its parts as rows of their own, 1.5 m
     * of rope and 0.25 kg of clips, without a bundle row.
     *
     * @return Item[]
     */
    private function measuredLineAsSeparateRows(): array
    {
        $rope = Rows::item(['sku' => 'rope-m', 'product_id' => 60, 'product_type' => 'simple', 'qty_ordered' => 1.5, 'is_qty_decimal' => 1, 'is_virtual' => 0]);
        $clips = Rows::item(['sku' => 'clips-kg', 'product_id' => 61, 'product_type' => 'simple', 'qty_ordered' => 0.25, 'is_qty_decimal' => 1, 'is_virtual' => 0]);
        return [$rope, $clips];
    }
}
