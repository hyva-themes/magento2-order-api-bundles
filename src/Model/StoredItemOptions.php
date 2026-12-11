<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use InvalidArgumentException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\ResourceModel\Order\Item as OrderItemResource;

/**
 * Reads the product options order item rows are stored with, for many rows in one query.
 */
class StoredItemOptions
{
    public function __construct(
        private readonly OrderItemResource $itemResource,
        private readonly Json $json,
    ) {
    }

    /**
     * @param int[] $itemIds
     * @return array<int, array<string, mixed>> by item id; a row that is not stored, stores no options, or stores
     *     options that do not decode to a non-empty array is left out
     */
    public function read(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_filter($itemIds, static fn (int $id): bool => $id > 0)));
        if ($itemIds === []) {
            return [];
        }
        $connection = $this->itemResource->getConnection();
        $select = $connection->select()
            ->from($this->itemResource->getMainTable(), ['item_id', 'product_options'])
            ->where('item_id IN (?)', $itemIds);
        $options = [];
        foreach ($connection->fetchPairs($select) as $itemId => $stored) {
            $decoded = $this->decode($stored);
            if ($decoded !== []) {
                $options[(int) $itemId] = $decoded;
            }
        }
        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(mixed $stored): array
    {
        if (!is_string($stored) || $stored === '') {
            return [];
        }
        try {
            $decoded = $this->json->unserialize($stored);
        } catch (InvalidArgumentException) {
            return [];
        }
        return is_array($decoded) ? $decoded : [];
    }
}
