<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Fixture;

use Magento\Sales\Model\Order\Item;

/**
 * Order rows as the web API hands them to the repository: real order items,
 * built without the constructor Magento injects, holding only data. A component's
 * `parent_item` is a copy that is not on the order, the way the web API
 * deserializes it.
 */
class Rows
{
    /**
     * @param array<int, array{0: int, 1: int[], 2?: int}> $chosen per option: option id, selection ids, option_qty
     * @param array<string, mixed> $description the bundle row's description attributes
     */
    public static function bundle(string $sku, int $productId, float $qty, array $chosen, array $description = []): Item
    {
        $bundle = self::item([
            'sku' => $sku,
            'name' => $sku,
            'product_id' => $productId,
            'product_type' => 'bundle',
            'qty_ordered' => $qty,
            'store_id' => 1,
        ], $description);
        $bundle->setData('product_option', self::productOption($chosen));
        return $bundle;
    }

    /**
     * @param array<string, mixed> $description the component's description attributes
     */
    public static function component(
        string $sku,
        int $productId,
        float $qty,
        float $price,
        string $bundleSku,
        array $description = [],
        string $parentType = 'bundle',
    ): Item {
        $component = self::item([
            'sku' => $sku,
            'name' => 'Name of ' . $sku,
            'product_id' => $productId,
            'product_type' => 'simple',
            'qty_ordered' => $qty,
            'price' => $price,
            'store_id' => 1,
        ], $description);
        $component->setData('parent_item', self::item(['sku' => $bundleSku, 'product_type' => $parentType]));
        return $component;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $description
     */
    public static function item(array $data, array $description = []): Item
    {
        $item = new class ($data) extends Item {
            public function __construct(array $data)
            {
                $this->setData($data);
            }
        };
        $item->setData('extension_attributes', new DescriptionExtension($description));
        return $item;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function bundleDescription(string $priceType = 'dynamic', string $shipmentType = 'together', array $values = []): array
    {
        return $values + ['bundle_price_type' => $priceType, 'bundle_shipment_type' => $shipmentType];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function componentDescription(int $optionId, int $selectionId, float $price, array $values = []): array
    {
        return $values + [
            'bundle_option_id' => $optionId,
            'bundle_option_title' => 'Option ' . $optionId,
            'bundle_selection_id' => $selectionId,
            'bundle_selection_price' => $price,
        ];
    }

    /**
     * @param array<int, array{0: int, 1: int[], 2?: int}> $chosen
     */
    private static function productOption(array $chosen): object
    {
        $options = array_map(static fn (array $option): object => new class ($option) {
            /** @param array{0: int, 1: int[], 2?: int} $option */
            public function __construct(private array $option)
            {
            }

            public function setOptionQty(float $qty): self
            {
                $this->option[2] = $qty;
                return $this;
            }

            public function getOptionId(): int
            {
                return $this->option[0];
            }

            /** @return int[] */
            public function getOptionSelections(): array
            {
                return $this->option[1];
            }

            public function getOptionQty(): int|float|null
            {
                return $this->option[2] ?? null;
            }
        }, $chosen);
        $extension = new class ($options) {
            /** @param object[] $options */
            public function __construct(private readonly array $options)
            {
            }

            /** @return object[] */
            public function getBundleOptions(): array
            {
                return $this->options;
            }
        };
        return new class ($extension) {
            public function __construct(private readonly object $extension)
            {
            }

            public function getExtensionAttributes(): object
            {
                return $this->extension;
            }
        };
    }
}
