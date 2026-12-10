<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Model\BundleTypesOnRead;
use Hyva\OrderApiBundles\Test\Unit\Fixture\Rows;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A stored order as the order repository reads it: each bundle row states its price type and shipment type.
 */
class BundleTypesOnReadTest extends TestCase
{
    #[Test]
    #[DataProvider('storedTypes')]
    public function a_bundle_row_states_the_types_it_was_stored_with(
        int|string $calculations,
        int|string $shipment,
        string $priceType,
        string $shipmentType,
    ): void {
        $bundle = Rows::bundle('trio', 170, 2, []);
        $bundle->setProductOptions(['product_calculations' => $calculations, 'shipment_type' => $shipment]);

        (new BundleTypesOnRead())->fill($this->order([$bundle]));

        self::assertSame(
            [$priceType, $shipmentType],
            [$bundle->getExtensionAttributes()->getBundlePriceType(), $bundle->getExtensionAttributes()->getBundleShipmentType()],
        );
    }

    public static function storedTypes(): array
    {
        return [
            'dynamic, together' => [0, 0, 'dynamic', 'together'],
            'fixed, separately' => [1, 1, 'fixed', 'separately'],
            'stored as strings' => ['1', '0', 'fixed', 'together'],
        ];
    }

    #[Test]
    public function a_bundle_row_that_stores_no_types_and_the_other_rows_get_nothing(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, []);
        $bundle->setProductOptions(['bundle_options' => []]);
        $lamp = Rows::item(['sku' => 'lamp', 'product_type' => 'simple']);
        $lamp->setProductOptions(['product_calculations' => 1, 'shipment_type' => 1]);

        (new BundleTypesOnRead())->fill($this->order([$bundle, $lamp]));

        foreach ([$bundle, $lamp] as $row) {
            self::assertNull($row->getExtensionAttributes()->getBundlePriceType());
            self::assertNull($row->getExtensionAttributes()->getBundleShipmentType());
        }
    }

    private function order(array $items): OrderInterface
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getItems')->willReturn($items);
        return $order;
    }
}
