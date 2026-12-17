<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Plugin;

use Hyva\OrderApiBundles\Model\StoredItemOptions;
use Hyva\OrderApiBundles\Plugin\RestoreStoredItemOptionsPlugin;
use Hyva\OrderApiBundles\Test\Unit\Fixture\Rows;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\ResourceModel\Order\Item as OrderItemResource;
use Magento\Sales\Model\ResourceModel\Order\Relation;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * An order read with GET /V1/orders/{id} and posted back with its item ids: before its items are saved, every
 * row the database holds gets back the product options it is stored with.
 */
class RestoreStoredItemOptionsPluginTest extends TestCase
{
    private const NO_CORE_FIX = 'Hyva\OrderApiBundles\Test\Unit\Plugin\NoSuchCoreClass';

    private const BUNDLE_OPTIONS = [
        'info_buyRequest' => ['qty' => 2, 'bundle_option' => [9 => [9]]],
        'bundle_options' => [9 => ['option_id' => 9, 'label' => 'Floor lamp', 'value' => []]],
        'product_calculations' => 0,
        'shipment_type' => 1,
    ];

    private const COMPONENT_OPTIONS = [
        'info_buyRequest' => ['qty' => 2],
        'bundle_selection_attributes' => '{"price":100,"qty":1,"option_label":"Floor lamp","option_id":9}',
    ];

    private AdapterInterface&MockObject $connection;

    /** @var string[][] the item ids each query asked for */
    private array $queriedFor = [];

    /** @var int[] the order each query was limited to */
    private array $queriedOrders = [];

    #[Test]
    public function aStoredBundleRowAndItsComponentsGetTheirStoredOptionsBack(): void
    {
        $bundle = $this->postedBack(Rows::bundle('trio', 170, 2, [[9, [9]]]), 101);
        $lamp = $this->postedBack(Rows::component('lamp', 40, 2, 100, 'trio'), 102);
        $sconce = $this->postedBack(Rows::component('sconce', 62, 4, 20, 'trio'), 103);
        $this->stored([101 => self::BUNDLE_OPTIONS, 102 => self::COMPONENT_OPTIONS, 103 => ['info_buyRequest' => ['qty' => 4]]]);

        $this->restore($this->order([$bundle, $lamp, $sconce]));

        self::assertSame(self::BUNDLE_OPTIONS, $bundle->getProductOptions());
        self::assertSame(self::COMPONENT_OPTIONS, $lamp->getProductOptions());
        self::assertSame(['info_buyRequest' => ['qty' => 4]], $sconce->getProductOptions());
    }

    #[Test]
    public function theStoredOptionsReplaceTheOnesTheRowWasPostedWith(): void
    {
        $bundle = $this->postedBack(Rows::bundle('trio', 170, 2, [[9, [9]]]), 101);
        $bundle->setProductOptions(['info_buyRequest' => ['qty' => 5], 'posted' => true]);
        $this->stored([101 => self::BUNDLE_OPTIONS]);

        $this->restore($this->order([$bundle]));

        self::assertSame(self::BUNDLE_OPTIONS, $bundle->getProductOptions());
    }

    #[Test]
    public function aRowWithoutAnItemIdIsLeftAsPosted(): void
    {
        $stored = $this->postedBack(Rows::item(['sku' => 'mug', 'product_type' => 'simple']), 201);
        $new = Rows::item(['sku' => 'cap', 'product_type' => 'simple']);
        $new->setProductOptions(['info_buyRequest' => ['qty' => 1]]);
        $this->stored([201 => ['info_buyRequest' => ['qty' => 3]]]);

        $this->restore($this->order([$stored, $new]));

        self::assertSame(['info_buyRequest' => ['qty' => 1]], $new->getProductOptions());
        self::assertSame([['201']], $this->queriedFor);
    }

    #[Test]
    public function aNewOrderIsNotReadAtAll(): void
    {
        $new = Rows::item(['sku' => 'cap', 'product_type' => 'simple']);
        $this->connection->expects(self::never())->method('fetchPairs');

        $this->restore($this->order([$new], null));
        $this->restore($this->order([$new]));

        self::assertNull($new->getProductOptions());
    }

    #[Test]
    public function anItemIdTheDatabaseDoesNotHoldIsLeftAsPosted(): void
    {
        $unknown = $this->postedBack(Rows::item(['sku' => 'mug', 'product_type' => 'simple']), 999);
        $unknown->setProductOptions(['info_buyRequest' => ['qty' => 1]]);
        $this->stored([]);

        $this->restore($this->order([$unknown]));

        self::assertSame(['info_buyRequest' => ['qty' => 1]], $unknown->getProductOptions());
    }

    #[Test]
    public function aRowStoredWithoutOptionsOrWithOptionsThatDoNotDecodeIsLeftAsPosted(): void
    {
        $empty = $this->postedBack(Rows::item(['sku' => 'mug', 'product_type' => 'simple']), 301);
        $broken = $this->postedBack(Rows::item(['sku' => 'cap', 'product_type' => 'simple']), 302);
        $none = $this->postedBack(Rows::item(['sku' => 'pen', 'product_type' => 'simple']), 303);
        $this->connection->method('fetchPairs')->willReturn([301 => '[]', 302 => '{not json', 303 => null]);

        $this->restore($this->order([$empty, $broken, $none]));

        foreach ([$empty, $broken, $none] as $row) {
            self::assertNull($row->getProductOptions());
        }
    }

    #[Test]
    public function aRowThatIsNotPartOfABundleGetsItsStoredOptionsBackToo(): void
    {
        $options = [
            'info_buyRequest' => ['qty' => 1, 'super_attribute' => [93 => 52]],
            'attributes_info' => [['label' => 'Color', 'value' => 'Blue']],
            'simple_sku' => 'shirt-blue',
        ];
        $shirt = $this->postedBack(Rows::item(['sku' => 'shirt-blue', 'product_type' => 'configurable']), 401);
        $this->stored([401 => $options]);

        $this->restore($this->order([$shirt]));

        self::assertSame($options, $shirt->getProductOptions());
    }

    #[Test]
    public function allRowsOfTheOrderAreReadInOneQuery(): void
    {
        $rows = [];
        foreach ([501, 502, 503, 504] as $itemId) {
            $rows[] = $this->postedBack(Rows::item(['sku' => 'sku-' . $itemId, 'product_type' => 'simple']), $itemId);
        }
        $this->connection->expects(self::once())->method('fetchPairs')->willReturn([]);

        $this->restore($this->order($rows));

        self::assertSame([['501', '502', '503', '504']], $this->queriedFor);
    }

    #[Test]
    public function onlyRowsOfTheOrderBeingSavedAreRead(): void
    {
        // item 601 is a row of order 8; order 7 is posted with its id
        $foreign = $this->postedBack(Rows::item(['sku' => 'mug', 'product_type' => 'simple']), 601);
        $table = [601 => ['order_id' => 8, 'product_options' => json_encode(['info_buyRequest' => ['qty' => 9]])]];
        $this->connection->method('fetchPairs')->willReturnCallback(function () use ($table): array {
            $rows = array_filter($table, fn (array $row): bool => in_array($row['order_id'], $this->queriedOrders, true));
            return array_map(static fn (array $row): string => $row['product_options'], $rows);
        });

        $this->restore($this->order([$foreign], 7));

        self::assertSame([7], $this->queriedOrders);
        self::assertNull($foreign->getProductOptions(), 'another order\'s options are never set on the row');
    }

    #[Test]
    public function nothingIsReadOrChangedWhereCoreRestoresTheOptionsItself(): void
    {
        $bundle = $this->postedBack(Rows::bundle('trio', 170, 2, [[9, [9]]]), 101);
        $bundle->setProductOptions(['info_buyRequest' => ['qty' => 2]]);
        $this->connection->expects(self::never())->method('select');
        $this->connection->expects(self::never())->method('fetchPairs');

        $this->restore($this->order([$bundle]), self::class);

        self::assertSame(['info_buyRequest' => ['qty' => 2]], $bundle->getProductOptions());
    }

    protected function setUp(): void
    {
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->connection->method('select')->willReturnCallback(function (): Select {
            $select = $this->createMock(Select::class);
            $select->method('from')->willReturnSelf();
            $select->method('where')->willReturnCallback(function (string $condition, mixed $value) use ($select): Select {
                if ($condition === 'order_id = ?') {
                    $this->queriedOrders[] = $value;
                } else {
                    $this->queriedFor[] = array_map('strval', $value);
                }
                return $select;
            });
            return $select;
        });
    }

    /**
     * @param array<int, array<string, mixed>> $rows stored options by item id
     */
    private function stored(array $rows): void
    {
        $this->connection->method('fetchPairs')->willReturn(array_map('json_encode', $rows));
    }

    private function restore(Order $order, string $coreFix = self::NO_CORE_FIX): void
    {
        $resource = $this->createMock(OrderItemResource::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getMainTable')->willReturn('sales_order_item');
        $plugin = new RestoreStoredItemOptionsPlugin(new StoredItemOptions($resource, new Json()), $coreFix);

        $plugin->beforeProcessRelation($this->createMock(Relation::class), $order);
    }

    private function postedBack(Item $item, int $itemId): Item
    {
        $item->setItemId($itemId);
        return $item;
    }

    /**
     * @param Item[] $items
     */
    private function order(array $items, ?int $orderId = 7): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn($orderId);
        $order->method('getItems')->willReturn($items);
        return $order;
    }
}
