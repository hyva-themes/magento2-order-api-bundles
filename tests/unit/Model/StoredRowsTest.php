<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Model\StoredRows;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Sales\Model\ResourceModel\Order\Item as OrderItemResource;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Stored rows are read with the order each is on and its type, in one query.
 */
class StoredRowsTest extends TestCase
{
    #[Test]
    public function eachStoredRowIsReadWithItsOrderAndItsType(): void
    {
        $rows = $this->storedRows([
            ['item_id' => '500', 'order_id' => '77', 'product_type' => 'bundle'],
            ['item_id' => '900', 'order_id' => '12', 'product_type' => 'configurable'],
        ])->read([500, 900, 0, 500]);

        self::assertSame([
            500 => ['order_id' => 77, 'product_type' => 'bundle'],
            900 => ['order_id' => 12, 'product_type' => 'configurable'],
        ], $rows);
    }

    #[Test]
    public function noIdsReadNothing(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('fetchAll');
        $resource = $this->createMock(OrderItemResource::class);
        $resource->method('getConnection')->willReturn($connection);

        self::assertSame([], (new StoredRows($resource))->read([0, -1]));
    }

    /**
     * @param array<int, array<string, string>> $answer what the table answers
     */
    private function storedRows(array $answer): StoredRows
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->expects(self::once())->method('where')->with('item_id IN (?)', [500, 900])->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchAll')->willReturn($answer);
        $resource = $this->createMock(OrderItemResource::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('sales_order_item');
        return new StoredRows($resource);
    }
}
