<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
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
    public function anOrderReadByIdGetsItsBundleTypes(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $bundleTypes = $this->createMock(BundleTypesOnRead::class);
        $bundleTypes->expects(self::once())->method('fill')->with($order);

        $read = (new AddBundleTypesPlugin($bundleTypes))->afterGet($this->createMock(OrderRepositoryInterface::class), $order);

        self::assertSame($order, $read);
    }

    #[Test]
    public function everyOrderOfAListGetsItsBundleTypes(): void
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
