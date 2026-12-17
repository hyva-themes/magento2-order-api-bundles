<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Fixture;

use Hyva\OrderApiBundles\Model\CatalogComponents;
use Hyva\OrderApiBundles\Model\Quantities;
use Hyva\OrderApiBundles\Model\StorefrontEnvironment;
use Magento\Bundle\Model\Product\Type as BundleType;
use Magento\Bundle\Model\ResourceModel\Option\Collection as OptionCollection;
use Magento\Bundle\Model\ResourceModel\Selection\Collection as SelectionCollection;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Store\Model\App\Emulation;

/**
 * The catalog behind the undescribed cases, for a TestCase to mock with.
 */
trait LightingTrioCatalog
{
    /** @var string[] where the catalog was read, in order */
    private array $catalogReads = [];

    /**
     * The Lighting Trio as the catalog holds it: option 9 (Floor lamp, selection 9, product 40) and
     * option 11 (Wall light, selection 11, product 62).
     */
    private function catalog(int $priceType = 0, int $shipmentType = 1, float $selectionPrice = 0.0): CatalogComponents
    {
        $selections = [
            9 => $this->product(['entity_id' => 40, 'selection_id' => 9, 'option_id' => 9, 'sku' => 'lamp-arc-floor', 'name' => 'Arc Floor Lamp']),
            11 => $this->product(['entity_id' => 62, 'selection_id' => 11, 'option_id' => 11, 'sku' => 'sconce-wall-brass', 'name' => 'Brass Sconce']),
        ];
        $type = $this->createMock(BundleType::class);
        $type->method('getSelectionsByIds')->willReturnCallback(function (array $ids) use ($selections): SelectionCollection {
            $collection = $this->createMock(SelectionCollection::class);
            $collection->method('getItems')->willReturn(array_values(array_intersect_key($selections, array_flip($ids))));
            return $collection;
        });
        $options = $this->createMock(OptionCollection::class);
        $options->method('getItemById')->willReturnCallback(static fn ($id): DataObject => new DataObject([
            'title' => ['9' => 'Floor lamp', '11' => 'Wall light'][(string) $id] ?? null,
        ]));
        $type->method('getOptionsByIds')->willReturn($options);
        $priceModel = new class ($selectionPrice) {
            public function __construct(private readonly float $price)
            {
            }

            public function getSelectionFinalTotalPrice(): float
            {
                return $this->price;
            }
        };
        $bundle = $this->product(['entity_id' => 170, 'price_type' => $priceType, 'shipment_type' => $shipmentType], $priceModel);
        $bundle->setTypeInstance($type);
        $repository = $this->createMock(ProductRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(function (int $productId, bool $editMode, int $storeId) use ($bundle): Product {
            self::assertSame(170, $productId);
            $this->catalogReads[] = 'product in store ' . $storeId;
            return $bundle;
        });
        return new CatalogComponents($repository, new Quantities(), $this->storefront());
    }

    /**
     * The store view environment, which records into catalogReads where it starts and stops.
     */
    private function storefront(): StorefrontEnvironment
    {
        $emulation = $this->createMock(Emulation::class);
        $emulation->method('startEnvironmentEmulation')->willReturnCallback(function (int $storeId): void {
            $this->catalogReads[] = 'start ' . $storeId;
        });
        $emulation->method('stopEnvironmentEmulation')->willReturnCallback(function () use ($emulation): Emulation {
            $this->catalogReads[] = 'stop';
            return $emulation;
        });
        return new StorefrontEnvironment($emulation);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function product(array $data, ?object $priceModel = null): Product
    {
        // A product holding only data, built without the catalog's constructor
        return new class ($data, $priceModel) extends Product {
            public function __construct(array $data, private readonly ?object $priceModel)
            {
                $this->setData($data);
            }

            public function getPriceModel()
            {
                return $this->priceModel;
            }

            // Magento asks the product's type for the sku; this one has none
            public function getSku()
            {
                return $this->_getData('sku');
            }
        };
    }
}
