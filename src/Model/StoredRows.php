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
 * Reads order item rows as they are stored, for many rows in one query: the order each is on, what it is, the
 * type of the row it is stored under, and the choice a bundle row's buy request keeps.
 */
class StoredRows
{
    public function __construct(
        private readonly OrderItemResource $itemResource,
        private readonly StoredItemOptions $storedOptions,
    ) {
    }

    /**
     * @param int[] $itemIds
     * @return array<int, array{order_id: int, product_id: int, product_type: string, parent_product_type: string,
     *     chosen: array<int, int[]>, chosen_qty: array<int, int>}> by item id; an id that is not stored is left
     *     out. `chosen` holds the selection ids by option id, sorted, of the options the buy request chooses
     *     anything under; `chosen_qty` the quantity of each of those options as the order read answers it.
     */
    public function read(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_filter($itemIds, static fn (int $id): bool => $id > 0)));
        if ($itemIds === []) {
            return [];
        }
        $connection = $this->itemResource->getConnection();
        $table = $this->itemResource->getMainTable();
        $select = $connection->select()
            ->from(['item' => $table], ['item_id', 'order_id', 'product_id', 'product_type', 'product_options'])
            ->joinLeft(
                ['parent' => $table],
                'parent.item_id = item.parent_item_id',
                ['parent_product_type' => 'product_type'],
            )
            ->where('item.item_id IN (?)', $itemIds);
        $rows = [];
        foreach ($connection->fetchAll($select) as $stored) {
            $buyRequest = $this->storedOptions->decode($stored['product_options'] ?? null)['info_buyRequest'] ?? [];
            $chosen = $this->chosen(is_array($buyRequest) ? $buyRequest : []);
            $rows[(int) $stored['item_id']] = [
                'order_id' => (int) $stored['order_id'],
                'product_id' => (int) $stored['product_id'],
                'product_type' => (string) $stored['product_type'],
                'parent_product_type' => (string) ($stored['parent_product_type'] ?? ''),
                'chosen' => $chosen,
                'chosen_qty' => $this->chosenQty(is_array($buyRequest) ? $buyRequest : [], array_keys($chosen)),
            ];
        }
        return $rows;
    }

    /**
     * The buy request's `bundle_option`: a selection id, or a list of them, by option id; an option chosen
     * without a selection is left out, as the order read leaves it out.
     *
     * @param array<string, mixed> $buyRequest
     * @return array<int, int[]>
     */
    private function chosen(array $buyRequest): array
    {
        $bundleOption = $buyRequest['bundle_option'] ?? null;
        if (!is_array($bundleOption)) {
            return [];
        }
        $chosen = [];
        foreach ($bundleOption as $optionId => $selections) {
            $selectionIds = array_map('intval', array_filter(
                is_array($selections) ? $selections : [$selections],
                static fn ($selection): bool => is_numeric($selection) && (int) $selection > 0,
            ));
            if ($selectionIds !== []) {
                $selectionIds = array_values(array_unique($selectionIds));
                sort($selectionIds);
                $chosen[(int) $optionId] = $selectionIds;
            }
        }
        ksort($chosen);
        return $chosen;
    }

    /**
     * The buy request's `bundle_option_qty` of the chosen options, as a whole number, which is how the order
     * read answers `option_qty`; an option without one has 1, as the order read gives it.
     *
     * @param array<string, mixed> $buyRequest
     * @param int[] $optionIds
     * @return array<int, int>
     */
    private function chosenQty(array $buyRequest, array $optionIds): array
    {
        $stated = is_array($buyRequest['bundle_option_qty'] ?? null) ? $buyRequest['bundle_option_qty'] : [];
        $quantities = [];
        foreach ($optionIds as $optionId) {
            $qty = $stated[$optionId] ?? null;
            $quantities[$optionId] = is_numeric($qty) ? (int) $qty : 1;
        }
        return $quantities;
    }
}
