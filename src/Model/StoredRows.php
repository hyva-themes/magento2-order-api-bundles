<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Magento\Sales\Model\ResourceModel\Order\Item as OrderItemResource;

/**
 * Reads order item rows as they are stored, for many rows in one query: the order each is on and its type.
 */
class StoredRows
{
    public function __construct(
        private readonly OrderItemResource $itemResource,
    ) {
    }

    /**
     * @param int[] $itemIds
     * @return array<int, array{order_id: int, product_type: string}> by item id; an id that is not stored is
     *     left out
     */
    public function read(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_filter($itemIds, static fn (int $id): bool => $id > 0)));
        if ($itemIds === []) {
            return [];
        }
        $connection = $this->itemResource->getConnection();
        $select = $connection->select()
            ->from($this->itemResource->getMainTable(), ['item_id', 'order_id', 'product_type'])
            ->where('item_id IN (?)', $itemIds);
        $rows = [];
        foreach ($connection->fetchAll($select) as $stored) {
            $rows[(int) $stored['item_id']] = [
                'order_id' => (int) $stored['order_id'],
                'product_type' => (string) $stored['product_type'],
            ];
        }
        return $rows;
    }
}
