<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Plugin;

use Hyva\OrderApiBundles\Model\BundleTypesOnRead;
use Hyva\OrderApiBundles\Plugin\AddBundleTypesPlugin;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class AddBundleTypesPluginTest extends TestCase
{
    #[Test]
    public function an_order_read_by_id_gets_its_bundle_types(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $bundleTypes = $this->createMock(BundleTypesOnRead::class);
        $bundleTypes->expects(self::once())->method('fill')->with($order);

        $read = (new AddBundleTypesPlugin($bundleTypes))->afterGet($this->createMock(OrderRepositoryInterface::class), $order);

        self::assertSame($order, $read);
    }

    #[Test]
    public function every_order_of_a_list_gets_its_bundle_types(): void
    {
        $orders = [$this->createMock(OrderInterface::class), $this->createMock(OrderInterface::class)];
        $result = $this->createMock(OrderSearchResultInterface::class);
        $result->method('getItems')->willReturn($orders);
        $filled = [];
        $bundleTypes = $this->createMock(BundleTypesOnRead::class);
        $bundleTypes->method('fill')->willReturnCallback(static function (OrderInterface $order) use (&$filled): void {
            $filled[] = $order;
        });

        $read = (new AddBundleTypesPlugin($bundleTypes))->afterGetList($this->createMock(OrderRepositoryInterface::class), $result);

        self::assertSame($result, $read);
        self::assertSame($orders, $filled);
    }
}
