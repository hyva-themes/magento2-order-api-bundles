<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Model\StoredItemOptions;
use Hyva\OrderApiBundles\Model\StoredRows;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\ResourceModel\Order\Item as OrderItemResource;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Stored rows are read in one query with the order each is on, what it is, the type of the row it is under and
 * the choice its buy request keeps.
 */
class StoredRowsTest extends TestCase
{
    #[Test]
    public function eachStoredRowIsReadWithItsOrderItsTypeAndItsParentsType(): void
    {
        $rows = $this->storedRows([
            ['item_id' => '500', 'order_id' => '77', 'product_id' => '170', 'product_type' => 'bundle',
                'product_options' => '{"info_buyRequest":{"qty":2,"bundle_option":{"11":["11"],"9":[9]},"bundle_option_qty":{"9":1,"11":2}}}',
                'parent_product_type' => null],
            ['item_id' => '501', 'order_id' => '77', 'product_id' => '40', 'product_type' => 'simple',
                'product_options' => 'not json', 'parent_product_type' => 'bundle'],
        ])->read([500, 501, 0, 500]);

        self::assertSame([
            500 => ['order_id' => 77, 'product_id' => 170, 'product_type' => 'bundle', 'parent_product_type' => '',
                'chosen' => [9 => [9], 11 => [11]], 'chosen_qty' => [9 => 1, 11 => 2]],
            501 => ['order_id' => 77, 'product_id' => 40, 'product_type' => 'simple',
                'parent_product_type' => 'bundle', 'chosen' => [], 'chosen_qty' => []],
        ], $rows);
    }

    #[Test]
    public function aCheckoutBuyRequestIsReadAsTheOrderReadAnswersIt(): void
    {
        // a radio option as one selection id, an optional option left empty, a multiselect, quantities as
        // strings, and an option without a quantity
        $rows = $this->storedRows([
            ['item_id' => '600', 'order_id' => '78', 'product_id' => '170', 'product_type' => 'bundle',
                'product_options' => json_encode(['info_buyRequest' => [
                    'bundle_option' => ['9' => '9', '10' => '', '12' => ['14', '13']],
                    'bundle_option_qty' => ['9' => '1', '10' => '1'],
                ]]),
                'parent_product_type' => null],
        ])->read([600]);

        self::assertSame([9 => [9], 12 => [13, 14]], $rows[600]['chosen']);
        self::assertSame([9 => 1, 12 => 1], $rows[600]['chosen_qty']);
    }

    #[Test]
    public function noIdsReadNothing(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::never())->method('fetchAll');
        $resource = $this->createMock(OrderItemResource::class);
        $resource->method('getConnection')->willReturn($connection);

        self::assertSame([], (new StoredRows($resource, new StoredItemOptions($resource, new Json())))->read([0, -1]));
    }

    /**
     * @param array<int, array<string, string|null>> $answer what the table answers
     */
    private function storedRows(array $answer): StoredRows
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->expects(self::once())->method('where')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchAll')->willReturn($answer);
        $resource = $this->createMock(OrderItemResource::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('sales_order_item');
        return new StoredRows($resource, new StoredItemOptions($resource, new Json()));
    }
}
