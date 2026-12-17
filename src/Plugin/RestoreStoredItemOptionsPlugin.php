<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Plugin;

use Hyva\OrderApiBundles\Model\StoredItemOptions;
use Magento\Framework\Model\AbstractModel;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\ResourceModel\Order\Relation;
use Magento\Sales\Plugin\Model\ResourceModel\Order\Relation\AddExistingItemProductOptions;

/**
 * Gives every order item that is posted through the web API with an item id the product options its row is
 * stored with, before the order's items are saved. Only rows stored on the order being saved are read: an item id
 * of another order's row gets nothing.
 *
 * An item the web API builds from a request body carries no product options. Without them, the order item
 * repository saves the row with options rebuilt from the posted `product_option` alone: a bundle row loses
 * `bundle_options`, `product_calculations` and `shipment_type`, and a component row loses everything. With the
 * stored options in place, the repository merges the rebuilt buy request into them instead. Magento 2.4.9 and
 * higher do this in core (magento/magento2#38251); where core's own plugin exists, this one does nothing.
 */
class RestoreStoredItemOptionsPlugin
{
    private ?bool $coreRestores = null;

    /**
     * @param string $coreFix the class of core's own plugin, which Magento 2.4.9 added; where it exists, core
     *     restores the options
     */
    public function __construct(
        private readonly StoredItemOptions $storedItemOptions,
        private readonly string $coreFix = AddExistingItemProductOptions::class,
    ) {
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeProcessRelation(Relation $subject, AbstractModel $object): void
    {
        if (!$object instanceof OrderInterface || !$object->getId() || !$object->getItems() || $this->coreRestores()) {
            return;
        }
        $storedItems = [];
        foreach ($object->getItems() as $item) {
            if ($item instanceof Item && (int) $item->getItemId() > 0) {
                $storedItems[] = $item;
            }
        }
        if ($storedItems === []) {
            return;
        }
        $stored = $this->storedItemOptions->read(
            (int) $object->getId(),
            array_map(static fn (Item $item): int => (int) $item->getItemId(), $storedItems),
        );
        foreach ($storedItems as $item) {
            if (isset($stored[(int) $item->getItemId()])) {
                $item->setProductOptions($stored[(int) $item->getItemId()]);
            }
        }
    }

    private function coreRestores(): bool
    {
        return $this->coreRestores ??= class_exists($this->coreFix);
    }
}
