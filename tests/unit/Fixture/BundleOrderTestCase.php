<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Fixture;

use Hyva\OrderApiBundles\Model\BundleDescriptionReader;
use Hyva\OrderApiBundles\Model\BundleRowLinker;
use Hyva\OrderApiBundles\Model\CatalogComponents;
use Hyva\OrderApiBundles\Model\CheckoutOptions;
use Hyva\OrderApiBundles\Model\ChosenSelectionsReader;
use Hyva\OrderApiBundles\Model\DescribedComponents;
use Hyva\OrderApiBundles\Model\Quantities;
use Hyva\OrderApiBundles\Model\StoredRows;
use Hyva\OrderApiBundles\Model\StorefrontEnvironment;
use Hyva\OrderApiBundles\Model\VirtualRows;
use Magento\Bundle\Model\Product\Type as BundleType;
use Magento\Bundle\Model\ResourceModel\Option\Collection as OptionCollection;
use Magento\Bundle\Model\ResourceModel\Selection\Collection as SelectionCollection;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order\Item;
use Magento\Store\Model\App\Emulation;
use PHPUnit\Framework\TestCase;

/**
 * The linker and the catalog behind the undescribed cases, as the tests build them: the Lighting Trio in the
 * catalog, products that are virtual or not, rows the database holds, and orders as the web API hands them over.
 */
abstract class BundleOrderTestCase extends TestCase
{
    /** @var string[] where the catalog was read, in order */
    protected array $catalogReads = [];

    /**
     * The Lighting Trio as the catalog holds it: option 9 (Floor lamp, radio buttons, selection 9, product 40),
     * option 11 (Wall light, a drop-down, selection 11, product 62) and option 12 (Bulbs, checkboxes, selections
     * 121 and 122, products 70 and 71). No option is required and every quantity can be changed, unless asked.
     *
     * @param int[] $required the ids of the options that are required
     * @param array<int, float> $fixedQty the quantity the catalog fixes, by selection id
     */
    protected function catalog(
        int $priceType = 0,
        int $shipmentType = 1,
        float $selectionPrice = 0.0,
        array $required = [],
        array $fixedQty = [],
    ): CatalogComponents {
        $selections = [];
        $definitions = [
            9 => [40, 9, 'lamp-arc-floor', 'Arc Floor Lamp'],
            11 => [62, 11, 'sconce-wall-brass', 'Brass Sconce'],
            121 => [70, 12, 'bulb-warm', 'Warm Bulb'],
            122 => [71, 12, 'bulb-cool', 'Cool Bulb'],
        ];
        foreach ($definitions as $selectionId => [$productId, $optionId, $sku, $name]) {
            $selections[$selectionId] = $this->product([
                'entity_id' => $productId,
                'selection_id' => $selectionId,
                'option_id' => $optionId,
                'sku' => $sku,
                'name' => $name,
                'selection_can_change_qty' => isset($fixedQty[$selectionId]) ? 0 : 1,
                'selection_qty' => $fixedQty[$selectionId] ?? 1,
            ]);
        }
        $type = $this->createMock(BundleType::class);
        $type->method('getSelectionsByIds')->willReturnCallback(function (array $ids) use ($selections): SelectionCollection {
            $collection = $this->createMock(SelectionCollection::class);
            $collection->method('getItems')->willReturn(array_values(array_intersect_key($selections, array_flip($ids))));
            return $collection;
        });
        $optionRows = [];
        foreach ([9 => ['Floor lamp', 'radio'], 11 => ['Wall light', 'select'], 12 => ['Bulbs', 'checkbox']] as $optionId => [$title, $inputType]) {
            $optionRows[$optionId] = new DataObject([
                'option_id' => $optionId,
                'title' => $title,
                'type' => $inputType,
                'required' => in_array($optionId, $required, true) ? 1 : 0,
            ]);
        }
        $options = $this->createMock(OptionCollection::class);
        $options->method('getItems')->willReturn($optionRows);
        $options->method('getItemById')->willReturnCallback(static fn ($id): ?DataObject => $optionRows[(int) $id] ?? null);
        $type->method('getOptionsCollection')->willReturn($options);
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
    protected function storefront(): StorefrontEnvironment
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
    protected function product(array $data, ?object $priceModel = null): Product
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

    /**
     * The linker with the readers and writers it is built with in the store, and the catalog, the products and
     * the stored rows given.
     *
     * @param CatalogComponents|null $catalog null: a catalog that answers nothing
     * @param array<int, bool> $virtualByProductId the catalog's products by id, and whether each is virtual;
     *     any other product id is one the catalog does not hold
     * @param array<int, array<string, mixed>> $storedRows the rows the database holds, by item id
     */
    protected function linker(?CatalogComponents $catalog = null, array $virtualByProductId = [], array $storedRows = []): BundleRowLinker
    {
        return new BundleRowLinker(
            new ChosenSelectionsReader(),
            new BundleDescriptionReader(),
            new DescribedComponents(new Quantities()),
            $catalog ?? $this->createMock(CatalogComponents::class),
            new CheckoutOptions(new Json()),
            new VirtualRows($this->products($virtualByProductId)),
            $this->storedRows($storedRows),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows the rows the database holds, by item id
     */
    protected function storedRows(array $rows): StoredRows
    {
        $storedRows = $this->createMock(StoredRows::class);
        $storedRows->method('read')->willReturnCallback(
            static fn (array $itemIds): array => array_intersect_key($rows, array_flip($itemIds)),
        );
        return $storedRows;
    }

    /**
     * @param array<int, bool> $virtualByProductId the products by id, and whether each is virtual; any other
     *     product id is one the catalog does not hold
     */
    protected function products(array $virtualByProductId): ProductRepositoryInterface
    {
        $repository = $this->createMock(ProductRepositoryInterface::class);
        $repository->method('getById')->willReturnCallback(function (int $productId) use ($virtualByProductId): Product {
            if (!array_key_exists($productId, $virtualByProductId)) {
                throw new NoSuchEntityException();
            }
            $product = $this->createMock(Product::class);
            $product->method('isVirtual')->willReturn($virtualByProductId[$productId]);
            return $product;
        });
        return $repository;
    }

    /**
     * @param Item[] $items
     */
    protected function order(array $items, ?int $entityId = null, ?float $baseToOrderRate = null, ?int $storeId = null): OrderInterface
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getItems')->willReturn($items);
        $order->method('getStoreId')->willReturn($storeId);
        $order->method('getEntityId')->willReturn($entityId);
        $order->method('getBaseToOrderRate')->willReturn($baseToOrderRate);
        return $order;
    }
}
