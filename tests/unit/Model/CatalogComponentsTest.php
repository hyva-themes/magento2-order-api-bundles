<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Model\BundlePriceType;
use Hyva\OrderApiBundles\Model\BundleShipmentType;
use Hyva\OrderApiBundles\Model\CatalogComponents;
use Hyva\OrderApiBundles\Model\ChosenSelections;
use Hyva\OrderApiBundles\Model\ChosenSelectionsReader;
use Hyva\OrderApiBundles\Model\Quantities;
use Hyva\OrderApiBundles\Test\Unit\Fixture\Rows;
use Magento\Bundle\Model\Product\Type as BundleType;
use Magento\Bundle\Model\ResourceModel\Option\Collection as OptionCollection;
use Magento\Bundle\Model\ResourceModel\Selection\Collection as SelectionCollection;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * An undescribed bundle, placed against the catalog as it is when the order arrives.
 */
class CatalogComponentsTest extends TestCase
{
    #[Test]
    public function a_dynamic_bundle_takes_its_types_from_the_product_and_its_prices_from_the_rows(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1], [11, [11], 2]]);
        $sconce = Rows::component('sconce', 62, 4, 20, 'trio');
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        $match = $this->catalog(priceType: 0, shipmentType: 1)->place($bundle, [$sconce, $lamp], $this->chosen($bundle), 1.0);

        self::assertSame(BundlePriceType::Dynamic, $match->priceType);
        self::assertSame(BundleShipmentType::Separately, $match->shipmentType);
        self::assertCount(2, $match->components);
        [$first, $second] = $match->components;
        self::assertSame([$lamp, 9, 'Floor lamp', 9, 'Arc Floor Lamp', 100.0, 1.0], [
            $first->item, $first->optionId, $first->optionTitle, $first->selectionId, $first->selectionTitle, $first->unitPrice, $first->qtyPerBundle,
        ]);
        self::assertSame([$sconce, 11, 2.0], [$second->item, $second->optionId, $second->qtyPerBundle]);
    }

    #[Test]
    public function a_fixed_bundle_lists_the_catalogs_selection_prices(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 0, 'trio');

        $match = $this->catalog(priceType: 1, shipmentType: 0, selectionPrice: 85.0)->place($bundle, [$lamp], $this->chosen($bundle), 1.0);

        self::assertSame(BundlePriceType::Fixed, $match->priceType);
        self::assertSame(BundleShipmentType::Together, $match->shipmentType);
        self::assertSame(85.0, $match->components[0]->unitPrice);
        self::assertSame(85.0, $match->components[0]->listedUnitPrice);
    }

    #[Test]
    public function a_fixed_bundle_lists_the_catalogs_base_prices_in_the_orders_currency(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 0, 'trio');

        $match = $this->catalog(priceType: 1, selectionPrice: 85.0)->place($bundle, [$lamp], $this->chosen($bundle), 1.2);

        self::assertSame(85.0, $match->components[0]->unitPrice, 'the selection attributes keep the base price, as checkout does');
        self::assertEqualsWithDelta(102.0, $match->components[0]->listedUnitPrice, 0.00001, 'the bundle row lists it in the order currency');
    }

    #[Test]
    public function a_dynamic_bundle_lists_the_posted_prices_unconverted(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 120, 'trio');

        $match = $this->catalog(priceType: 0)->place($bundle, [$lamp], $this->chosen($bundle), 1.2);

        self::assertSame([120.0, 120.0], [$match->components[0]->unitPrice, $match->components[0]->listedUnitPrice]);
    }

    #[Test]
    public function a_selection_the_catalog_does_not_hold_is_refused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1], [10, [10], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        self::assertSame(
            'The bundle "trio" names the selection 10, which the catalog does not hold for it.',
            $this->refusal(fn () => $this->catalog()->place($bundle, [$lamp], $this->chosen($bundle), 1.0)),
        );
    }

    #[Test]
    public function selections_chosen_under_each_others_options_are_refused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [11], 1], [11, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');
        $sconce = Rows::component('sconce', 62, 2, 20, 'trio');

        self::assertSame(
            'The bundle "trio" names the selection "lamp-arc-floor" under an option it does not belong to.',
            $this->refusal(fn () => $this->catalog()->place($bundle, [$lamp, $sconce], $this->chosen($bundle), 1.0)),
        );
    }

    #[Test]
    public function a_line_in_another_quantity_than_the_row_states_is_refused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[11, [11], 1]]);
        $sconce = Rows::component('sconce', 62, 4, 20, 'trio');

        self::assertSame(
            'The bundle "trio" names the selection "sconce-wall-brass", and no line of it sells that product in that quantity.',
            $this->refusal(fn () => $this->catalog()->place($bundle, [$sconce], $this->chosen($bundle), 1.0)),
        );
    }

    #[Test]
    public function a_line_that_is_no_chosen_selection_is_refused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');
        $stray = Rows::component('vase', 99, 2, 10, 'trio');

        self::assertSame(
            'The line "vase" is not one of the selections the bundle "trio" names.',
            $this->refusal(fn () => $this->catalog()->place($bundle, [$lamp, $stray], $this->chosen($bundle), 1.0)),
        );
    }

    #[Test]
    public function a_bundle_the_catalog_does_not_hold_is_refused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $repository = $this->createMock(ProductRepositoryInterface::class);
        $repository->method('getById')->willThrowException(new NoSuchEntityException());

        self::assertSame(
            'The line "trio" names no bundle the catalog holds. Describe the bundle to place it without the catalog.',
            $this->refusal(fn () => (new CatalogComponents($repository, new Quantities()))->place($bundle, [], $this->chosen($bundle), 1.0)),
        );
    }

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
        $repository->method('getById')->with(170)->willReturn($bundle);
        return new CatalogComponents($repository, new Quantities());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function product(array $data, ?object $priceModel = null): Product
    {
        $product = new class extends Product {
            public ?object $priceModel = null;

            // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- a product holding only data
            public function __construct()
            {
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
        $product->setData($data);
        $product->priceModel = $priceModel;
        return $product;
    }

    private function chosen(Item $bundle): ChosenSelections
    {
        return (new ChosenSelectionsReader())->read($bundle);
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (LocalizedException $e) {
            return $e->getMessage();
        }
        self::fail('the bundle was not refused');
    }
}
