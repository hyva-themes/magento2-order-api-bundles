<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Exception;
use Hyva\OrderApiBundles\Model\BundleDescriptionReader;
use Hyva\OrderApiBundles\Model\BundlePriceType;
use Hyva\OrderApiBundles\Model\BundleRowLinker;
use Hyva\OrderApiBundles\Model\BundleShipmentType;
use Hyva\OrderApiBundles\Model\BundleTypesOnRead;
use Hyva\OrderApiBundles\Model\CatalogComponents;
use Hyva\OrderApiBundles\Model\CatalogMatch;
use Hyva\OrderApiBundles\Model\CheckoutOptions;
use Hyva\OrderApiBundles\Model\ChosenSelections;
use Hyva\OrderApiBundles\Model\ChosenSelectionsReader;
use Hyva\OrderApiBundles\Model\DescribedComponents;
use Hyva\OrderApiBundles\Model\LinkedComponent;
use Hyva\OrderApiBundles\Model\Quantities;
use Hyva\OrderApiBundles\Model\VirtualRows;
use Hyva\OrderApiBundles\Plugin\LinkBundleRowsPlugin;
use Hyva\OrderApiBundles\Test\Unit\Fixture\BundleOrderTestCase;
use Hyva\OrderApiBundles\Test\Unit\Fixture\Rows;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * The Lighting Trio, sold twice on one order: a floor lamp (option 9), a table
 * lamp (option 10) and two sconces (option 11) per bundle.
 */
class BundleRowLinkerTest extends BundleOrderTestCase
{
    private const CHOSEN = [[9, [9], 1], [10, [10], 1], [11, [11], 2]];

    // ---- the described path

    #[Test]
    public function aDescribedDynamicBundleIsLinkedAsTheCheckoutLinksIt(): void
    {
        [$bundle, $lamp, $table, $sconce] = $this->describedTrio('dynamic', 'together');

        $this->linker($this->catalogNeverAsked())->link($this->order([$bundle, $lamp, $table, $sconce]));

        foreach ([$lamp, $table, $sconce] as $component) {
            self::assertSame($bundle, $component->getParentItem(), $component->getSku() . ' points at the bundle row');
        }
        $options = $bundle->getProductOptions();
        self::assertSame(0, $options['product_calculations'], 'dynamic: the components carry the money');
        self::assertSame(0, $options['shipment_type'], 'shipped together');
        self::assertSame([9, 10, 11], array_keys($options['bundle_options']), 'one entry per option, keyed by its id');
        self::assertSame('11', $options['bundle_options']['11']['option_id'], 'option ids are strings, as checkout writes them');
        self::assertSame('Option 11', $options['bundle_options']['11']['label']);
        self::assertSame(
            [['title' => 'Name of sconce', 'qty' => 2.0, 'price' => 40.0]],
            $options['bundle_options']['11']['value'],
        );
        // JSON keeps 20.0 as 20, hence equality rather than identity for the figures
        self::assertEquals(
            ['price' => 20, 'qty' => 2, 'option_label' => 'Option 11', 'option_id' => '11'],
            json_decode($sconce->getProductOptions()['bundle_selection_attributes'], true),
        );
        self::assertSame('11', json_decode($sconce->getProductOptions()['bundle_selection_attributes'], true)['option_id']);
        self::assertSame(
            ['qty' => 2.0, 'bundle_option' => [9 => [9], 10 => [10], 11 => [11]], 'bundle_option_qty' => [9 => 1.0, 10 => 1.0, 11 => 2.0]],
            $lamp->getProductOptions()['info_buyRequest'],
        );
    }

    #[Test]
    public function aDescribedFixedBundleTakesItsPricesFromTheDescription(): void
    {
        [$bundle, $lamp, $table, $sconce] = $this->describedTrio('fixed', 'separately', componentPrice: 0.0);

        $this->linker($this->catalogNeverAsked())->link($this->order([$bundle, $lamp, $table, $sconce]));

        $options = $bundle->getProductOptions();
        self::assertSame(1, $options['product_calculations'], 'fixed: the bundle row carries the money');
        self::assertSame(1, $options['shipment_type'], 'shipped separately');
        self::assertEquals(20, json_decode($sconce->getProductOptions()['bundle_selection_attributes'], true)['price']);
        self::assertSame(100.0, $options['bundle_options']['9']['value'][0]['price']);
    }

    #[Test]
    public function theSameProductInTwoOptionsIsToldApartByItsSelection(): void
    {
        $bundle = Rows::bundle('pair', 180, 1, [[1, [101], 1], [2, [201], 1]], Rows::bundleDescription());
        $second = Rows::component('chair', 50, 1, 30, 'pair', Rows::componentDescription(2, 201, 30, ['bundle_option_title' => 'Second chair']));
        $first = Rows::component('chair', 50, 1, 30, 'pair', Rows::componentDescription(1, 101, 30, ['bundle_option_title' => 'First chair']));

        $this->linker($this->catalogNeverAsked())->link($this->order([$bundle, $second, $first]));

        self::assertSame('First chair', json_decode($first->getProductOptions()['bundle_selection_attributes'], true)['option_label']);
        self::assertSame('Second chair', json_decode($second->getProductOptions()['bundle_selection_attributes'], true)['option_label']);
    }

    #[Test]
    public function aQuantityPerBundleMayBeADecimalOnALineSoldInDecimals(): void
    {
        $bundle = Rows::bundle('rope', 190, 2, [[3, [31]]], Rows::bundleDescription());
        $rope = Rows::component('rope-m', 60, 3, 4, 'rope', Rows::componentDescription(3, 31, 4));
        $rope->setData('is_qty_decimal', 1);

        $this->linker($this->catalogNeverAsked())->link($this->order([$bundle, $rope]));

        self::assertSame(1.5, json_decode($rope->getProductOptions()['bundle_selection_attributes'], true)['qty']);
    }

    #[Test]
    public function theBuyRequestNamesTheQuantityPerBundleOfEachOptionWithOneSelection(): void
    {
        // no option_qty posted; option 12 has two selections
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]], [11, [11]], [12, [121, 122]]], Rows::bundleDescription());
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100));
        $sconces = Rows::component('sconce', 62, 6, 20, 'trio', Rows::componentDescription(11, 11, 20));
        $first = Rows::component('bulb-a', 70, 2, 5, 'trio', Rows::componentDescription(12, 121, 5));
        $second = Rows::component('bulb-b', 71, 4, 5, 'trio', Rows::componentDescription(12, 122, 5));

        $this->linker($this->catalogNeverAsked())->link($this->order([$bundle, $lamp, $sconces, $first, $second]));

        self::assertSame([9 => 1.0, 11 => 3.0], $sconces->getProductOptions()['info_buyRequest']['bundle_option_qty']);
        self::assertSame([9 => 1.0, 11 => 3.0, 12 => null], $this->postedOptionQuantities($bundle), 'core builds the bundle row\'s buy request from these');
    }

    #[Test]
    public function aDecimalQuantityPerBundleIsWrittenAsItIs(): void
    {
        $bundle = Rows::bundle('rope', 190, 2, [[3, [31]]], Rows::bundleDescription());
        $rope = Rows::component('rope-m', 60, 3, 4, 'rope', Rows::componentDescription(3, 31, 4));
        $rope->setData('is_qty_decimal', 1);

        $this->linker($this->catalogNeverAsked())->link($this->order([$bundle, $rope]));

        self::assertSame([3 => 1.5], $rope->getProductOptions()['info_buyRequest']['bundle_option_qty']);
        self::assertSame([3 => 1.5], $this->postedOptionQuantities($bundle));
    }

    #[Test]
    public function aQuantityPerBundleThatIsNotWholeIsRefusedOnALineSoldInUnits(): void
    {
        $bundle = Rows::bundle('rope', 190, 2, [[3, [31]]], Rows::bundleDescription());
        $rope = Rows::component('rope-m', 60, 3, 4, 'rope', Rows::componentDescription(3, 31, 4));

        self::assertSame(
            'The line "rope-m" sells 1.5 per bundle of "rope". Send a whole number per bundle, or set is_qty_decimal on the line.',
            $this->refusal([$bundle, $rope]),
        );
    }

    #[Test]
    public function aQuantityPerBundleThatCannotBeStoredIsRefused(): void
    {
        $bundle = Rows::bundle('rope', 190, 3, [[3, [31]]], Rows::bundleDescription());
        $rope = Rows::component('rope-m', 60, 1, 4, 'rope', Rows::componentDescription(3, 31, 4));
        $rope->setData('is_qty_decimal', 1);

        self::assertSame(
            'The line "rope-m" sells 1 for 3 bundles of "rope", which is not a quantity per bundle of at most 4 decimals.',
            $this->refusal([$bundle, $rope]),
        );
    }

    #[Test]
    public function theSameBundleTwiceLinksEachToItsOwnComponents(): void
    {
        [$first, $lampA, $tableA, $sconceA] = $this->describedTrio('dynamic', 'together');
        [$second, $lampB, $tableB, $sconceB] = $this->describedTrio('dynamic', 'together');

        $this->linker($this->catalogNeverAsked())->link($this->order([$first, $lampA, $tableA, $sconceA, $second, $lampB, $tableB, $sconceB]));

        self::assertSame($first, $sconceA->getParentItem());
        self::assertSame($second, $lampB->getParentItem());
    }

    // ---- the undescribed path

    #[Test]
    public function anUndescribedBundleIsLinkedAgainstTheCatalog(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, self::CHOSEN);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');
        $catalog = $this->createMock(CatalogComponents::class);
        $catalog->expects(self::once())->method('place')->willReturnCallback(
            static fn (Item $row, array $components) => new CatalogMatch(
                [new LinkedComponent($components[0], 9, 'Floor lamp', 9, 'Arc Floor Lamp', 100, 120, 1)],
                BundlePriceType::Fixed,
                BundleShipmentType::Separately,
            ),
        );

        $this->linker($catalog)->link($this->order([$bundle, $lamp]));

        self::assertSame($bundle, $lamp->getParentItem());
        self::assertSame(1, $bundle->getProductOptions()['product_calculations']);
        self::assertSame('Floor lamp', $bundle->getProductOptions()['bundle_options']['9']['label']);
        self::assertSame(120.0, $bundle->getProductOptions()['bundle_options']['9']['value'][0]['price'], 'listed in the order currency');
        self::assertEquals(100, json_decode($lamp->getProductOptions()['bundle_selection_attributes'], true)['price']);
    }

    #[Test]
    public function theCatalogIsGivenTheRateTheOrderWasPostedWith(): void
    {
        $rates = [];
        $catalog = $this->createMock(CatalogComponents::class);
        $catalog->method('place')->willReturnCallback(
            static function (Item $row, array $components, ChosenSelections $chosen, float $rate) use (&$rates): CatalogMatch {
                $rates[] = $rate;
                return new CatalogMatch([], BundlePriceType::Fixed, BundleShipmentType::Together);
            },
        );
        $rows = static fn (): array => [Rows::bundle('trio', 170, 2, self::CHOSEN), Rows::component('lamp', 40, 2, 0, 'trio')];

        $this->linker($catalog)->link($this->order($rows(), baseToOrderRate: 1.2));
        $this->linker($catalog)->link($this->order($rows()));

        self::assertSame([1.2, 1.0], $rates, 'an order that states no rate is in its base currency');
    }

    #[Test]
    public function theCatalogIsReadInTheOrdersStoreViewElseTheBundleRows(): void
    {
        $stores = [];
        $catalog = $this->createMock(CatalogComponents::class);
        $catalog->method('place')->willReturnCallback(
            static function (Item $row, array $components, ChosenSelections $chosen, float $rate, int $storeId) use (&$stores): CatalogMatch {
                $stores[] = $storeId;
                return new CatalogMatch([], BundlePriceType::Fixed, BundleShipmentType::Together);
            },
        );
        $rows = static fn (): array => [Rows::bundle('trio', 170, 2, self::CHOSEN), Rows::component('lamp', 40, 2, 0, 'trio')];

        $this->linker($catalog)->link($this->order($rows(), storeId: 3));
        $this->linker($catalog)->link($this->order($rows()));

        self::assertSame([3, 1], $stores, 'the bundle row of the fixture is in store 1');
    }

    #[Test]
    #[DataProvider('typesTheCatalogAgreesWith')]
    public function anOrderReadOverTheApiAndPostedAsANewOneIsLinkedAgainstTheCatalog(array $stated): void
    {
        // every id stripped, nested ones included; the bundle row keeps what the read returned of the two types
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]], $stated);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        $this->linker($this->catalogOfADynamicBundleShippedTogether())->link($this->order([$bundle, $lamp]));

        self::assertSame($bundle, $lamp->getParentItem());
        self::assertSame(0, $bundle->getProductOptions()['product_calculations'], 'dynamic: the components carry the money');
        self::assertSame(0, $bundle->getProductOptions()['shipment_type'], 'shipped together');
    }

    public static function typesTheCatalogAgreesWith(): array
    {
        return [
            'both types stated as the catalog has them' => [Rows::bundleDescription('dynamic', 'together')],
            'the price type stated as the catalog has it' => [['bundle_price_type' => 'dynamic']],
            'no type stated' => [[]],
        ];
    }

    #[Test]
    #[DataProvider('typesTheCatalogDisagreesWith')]
    public function anUndescribedBundleStatingATypeOtherThanTheCatalogsIsRefused(array $stated, string $refusal): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]], $stated);
        $lamp = Rows::component('lamp', 40, 2, 0, 'trio');
        $copy = $lamp->getParentItem();

        try {
            $this->linker($this->catalogOfADynamicBundleShippedTogether())->link($this->order([$bundle, $lamp]));
            self::fail('the order was not refused');
        } catch (LocalizedException $e) {
            self::assertSame($refusal, $e->getMessage());
        }

        self::assertNull($bundle->getProductOptions());
        self::assertSame($copy, $lamp->getParentItem());
    }

    public static function typesTheCatalogDisagreesWith(): array
    {
        return [
            'another price type' => [
                Rows::bundleDescription('fixed', 'together'),
                'The bundle "trio" states the price type "fixed", and the catalog has "dynamic" for it. '
                    . 'Send the whole description to link it as sold, or leave the types out.',
            ],
            'another shipment type' => [
                Rows::bundleDescription('dynamic', 'separately'),
                'The bundle "trio" states the shipment type "separately", and the catalog has "together" for it. '
                    . 'Send the whole description to link it as sold, or leave the types out.',
            ],
        ];
    }

    #[Test]
    #[DataProvider('valuesThatAreNoType')]
    public function anUndescribedBundleStatingAValueThatIsNoTypeIsRefusedBeforeTheCatalogIsRead(array $stated, string $refusal): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]], $stated);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        self::assertSame($refusal, $this->refusal([$bundle, $lamp]));
    }

    public static function valuesThatAreNoType(): array
    {
        return [
            'a price type' => [
                Rows::bundleDescription('Fixed', 'together'),
                'The bundle "trio" states the price type "Fixed"; send "dynamic" or "fixed".',
            ],
            'a shipment type' => [
                ['bundle_shipment_type' => 'apart'],
                'The bundle "trio" states the shipment type "apart"; send "together" or "separately".',
            ],
        ];
    }

    #[Test]
    public function aBundleRowWithItsTypesAndAComponentWithoutItsDescriptionIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1], [11, [11], 2]], Rows::bundleDescription());
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100));
        $sconce = Rows::component('sconce', 62, 4, 20, 'trio');

        self::assertStringStartsWith('The bundle "trio" is described in part.', $this->refusal([$bundle, $lamp, $sconce]));
    }

    // ---- what is left alone

    #[Test]
    public function aCheckoutOrderIsLeftAsTheCheckoutBuiltIt(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, self::CHOSEN);
        $bundle->setProductOptions(['bundle_options' => ['as checkout wrote it']]);
        $lamp = Rows::item(['sku' => 'lamp', 'product_id' => 40, 'qty_ordered' => 2]);
        $lamp->setData('parent_item', $bundle);

        $this->linker($this->catalogNeverAsked())->link($this->order([$bundle, $lamp]));

        self::assertSame(['bundle_options' => ['as checkout wrote it']], $bundle->getProductOptions());
        self::assertNull($lamp->getProductOptions());
    }

    #[Test]
    public function theChildOfAConfigurableIsLeftAsItArrived(): void
    {
        $child = Rows::component('shirt-red-m', 70, 1, 25, 'shirt', parentType: 'configurable');
        $copy = $child->getParentItem();

        $this->linker($this->catalogNeverAsked())->link($this->order([$child]));

        self::assertSame($copy, $child->getParentItem());
        self::assertNull($child->getProductOptions());
    }

    #[Test]
    public function aBundleRowNoComponentNamesIsLeftAsItArrived(): void
    {
        $bundle = Rows::bundle('trio', 170, 1, self::CHOSEN);

        $this->linker($this->catalogNeverAsked())->link($this->order([$bundle]));

        self::assertNull($bundle->getProductOptions());
    }

    #[Test]
    public function aSecondCallChangesNothing(): void
    {
        [$bundle, $lamp, $table, $sconce] = $this->describedTrio('dynamic', 'together');
        $order = $this->order([$bundle, $lamp, $table, $sconce]);
        $linker = $this->linker($this->catalogNeverAsked());
        $linker->link($order);
        $after = [$bundle->getProductOptions(), $lamp->getProductOptions(), $sconce->getProductOptions()];

        $linker->link($order);

        self::assertSame($after, [$bundle->getProductOptions(), $lamp->getProductOptions(), $sconce->getProductOptions()]);
        self::assertSame($bundle, $sconce->getParentItem());
    }

    #[Test]
    public function aSaveRetriedAfterItFailedWithAnIdLinksNothingTwice(): void
    {
        [$bundle, $lamp, $table, $sconce] = $this->describedTrio('dynamic', 'together');
        $order = $this->order([$bundle, $lamp, $table, $sconce], entityId: null);
        $linker = $this->linker($this->catalogNeverAsked());
        $linker->link($order);
        // the save failed after the order and its rows were given ids; the same objects come back
        $retried = $this->order([$bundle, $lamp, $table, $sconce], entityId: 77);
        foreach ([$bundle, $lamp, $table, $sconce] as $index => $row) {
            $row->setData('item_id', 500 + $index);
        }
        $after = [$bundle->getProductOptions(), $table->getProductOptions()];

        $linker->link($retried);

        self::assertSame($after, [$bundle->getProductOptions(), $table->getProductOptions()]);
    }

    #[Test]
    public function anOrderReadOverTheApiAndPostedBackKeepsTheOptionsItWasStoredWith(): void
    {
        [$bundle, $lamp, $table, $sconce] = $this->readBack();
        $copies = array_map(static fn (Item $row) => $row->getParentItem(), [$lamp, $table, $sconce]);

        $this->linker($this->catalogNeverAsked())->link($this->order([$bundle, $lamp, $table, $sconce], entityId: 77));

        foreach ([$bundle, $lamp, $table, $sconce] as $row) {
            self::assertNull($row->getProductOptions(), $row->getSku() . ': nothing is written, so the stored options stand');
        }
        self::assertSame($copies, array_map(static fn (Item $row) => $row->getParentItem(), [$lamp, $table, $sconce]));
    }

    #[Test]
    #[DataProvider('catalogsAStoredOrderNoLongerMatches')]
    public function anOrderLoadedFromTheDatabaseIsSavedAsStoredWhateverTheCatalogSaysNow(bool $productGone): void
    {
        // the catalog now disagrees with the types the read set on the bundle row, or no longer has the product
        $catalog = $this->createMock(CatalogComponents::class);
        $place = $catalog->expects(self::never())->method('place');
        if ($productGone) {
            $place->willThrowException(new NoSuchEntityException(__('The product that was requested doesn\'t exist.')));
        } else {
            $place->willReturn(new CatalogMatch([], BundlePriceType::Fixed, BundleShipmentType::Separately));
        }
        // as the repository loads it: every row with its item id, each component's parent item the bundle row
        // object on the order, and the two types put on the bundle row by the read plugin from the stored options
        $bundle = Rows::bundle('trio', 170, 2, self::CHOSEN);
        $bundle->setData('item_id', 500);
        $bundle->setData('product_options', ['product_calculations' => 0, 'shipment_type' => 0]);
        $components = [];
        foreach ([['lamp', 40, 2, 100], ['table', 43, 2, 60], ['sconce', 62, 4, 20]] as $index => [$sku, $productId, $qty, $price]) {
            $component = Rows::component($sku, $productId, $qty, $price, 'trio');
            $component->setData('item_id', 501 + $index);
            $component->setData('parent_item_id', 500);
            $component->setData('parent_item', $bundle);
            $component->setData('product_options', ['bundle_selection_attributes' => '{"price":"' . $price . '","qty":1}']);
            $components[] = $component;
        }
        $rows = [$bundle, ...$components];
        $order = $this->order($rows, entityId: 77);
        (new BundleTypesOnRead())->fill($order);
        self::assertSame('dynamic', $bundle->getExtensionAttributes()->getBundlePriceType());
        self::assertSame('together', $bundle->getExtensionAttributes()->getBundleShipmentType());
        $stored = array_map(static fn (Item $row) => $row->getProductOptions(), $rows);
        $reader = $this->createMock(BundleDescriptionReader::class);
        $reader->expects(self::never())->method('read');
        $reader->expects(self::never())->method('refuseOtherTypes');
        $linker = new BundleRowLinker(
            new ChosenSelectionsReader(),
            $reader,
            new DescribedComponents(new Quantities()),
            $catalog,
            new CheckoutOptions(new Json()),
            new VirtualRows($this->products([40 => true, 43 => true, 62 => true])),
            $this->storedRows([]),
        );

        (new LinkBundleRowsPlugin($linker))->beforeSave(
            $this->createMock(OrderRepositoryInterface::class),
            $order,
        );

        self::assertSame($stored, array_map(static fn (Item $row) => $row->getProductOptions(), $rows), 'nothing is written');
        foreach ($components as $component) {
            self::assertSame($bundle, $component->getParentItem(), $component->getSku() . ' still points at the bundle row');
            self::assertNull($component->getIsVirtual(), $component->getSku() . ' keeps its virtual flag');
        }
    }

    public static function catalogsAStoredOrderNoLongerMatches(): array
    {
        return [
            'the catalog now has other types' => [false],
            'the catalog no longer has the product' => [true],
        ];
    }

    #[Test]
    public function aStoredComponentIsLeftAlone(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');
        $lamp->setData('item_id', 501);

        $this->linker($this->catalogNeverAsked())->link($this->order([$bundle, $lamp]));

        self::assertNull($bundle->getProductOptions());
        self::assertNull($lamp->getProductOptions());
    }

    #[Test]
    #[DataProvider('waysToNameAStoredBundleRowByItemId')]
    public function aNewRowNamingAStoredBundleRowOfTheOrderByItemIdIsRefused(bool $postedWithTheOrder, bool $byParentItemId): void
    {
        $rows = $postedWithTheOrder ? $this->readBack() : [];
        $extra = Rows::component('lamp-spare', 44, 2, 30, 'trio');
        if ($byParentItemId) {
            $extra->setData('parent_item', null);
            $extra->setData('parent_item_id', 500);
        } else {
            $extra->getParentItem()->setData('item_id', 500);
            // without the order's rows, a copy that says it is a bundle is refused by its sku already
            $extra->getParentItem()->setData('product_type', $postedWithTheOrder ? 'bundle' : null);
        }

        self::assertSame(
            'The line "lamp-spare" names the bundle row 500 by item id, but that bundle row is already stored and cannot take a new line; send the line with a new bundle row.',
            $this->refusal([...$rows, $extra], 77, [500 => ['order_id' => 77, 'product_type' => 'bundle']]),
        );
        self::assertNull($extra->getProductOptions());
    }

    public static function waysToNameAStoredBundleRowByItemId(): array
    {
        return [
            'parent_item.item_id, with the order posted back' => [true, false],
            'parent_item.item_id, the new row alone' => [false, false],
            'parent_item_id, with the order posted back' => [true, true],
            'parent_item_id, the new row alone' => [false, true],
        ];
    }

    #[Test]
    public function aNewRowNamingAStoredBundleRowOfAnotherOrderIsRefused(): void
    {
        $extra = Rows::component('lamp-spare', 44, 2, 30, 'trio', parentType: 'simple');
        $extra->getParentItem()->setData('item_id', 900);

        self::assertSame(
            'The line "lamp-spare" names the stored bundle row 900, which is not on this order.',
            $this->refusal([$extra], 77, [900 => ['order_id' => 12, 'product_type' => 'bundle']]),
        );
    }

    #[Test]
    public function aNewRowNamingAStoredRowThatIsNoBundleIsLeftToCore(): void
    {
        $child = Rows::component('shirt-red-m', 70, 1, 25, 'shirt', parentType: 'configurable');
        $child->getParentItem()->setData('item_id', 600);
        $simple = Rows::item(['sku' => 'mug', 'product_id' => 80, 'qty_ordered' => 1, 'parent_item_id' => 601]);

        $this->linker($this->catalogNeverAsked(), storedRows: [
            600 => ['order_id' => 77, 'product_type' => 'configurable'],
        ])->link($this->order([$child, $simple], 77));

        self::assertNull($child->getProductOptions());
        self::assertNull($simple->getProductOptions());
    }

    #[Test]
    public function aNewOrderWithAPlaceholderParentItemIdIsLinked(): void
    {
        [$bundle, $lamp, $table, $sconce] = $this->describedTrio('dynamic', 'together');
        // core overwrites parent_item_id from the parent_item copy at save, so a client's own value proves nothing
        foreach ([$lamp, $table, $sconce] as $component) {
            $component->setData('parent_item_id', 1);
        }

        $this->linker($this->catalogNeverAsked())->link($this->order([$bundle, $lamp, $table, $sconce]));

        foreach ([$lamp, $table, $sconce] as $component) {
            self::assertSame($bundle, $component->getParentItem(), $component->getSku() . ' points at the bundle row');
        }
        self::assertSame(0, $bundle->getProductOptions()['product_calculations']);
    }

    #[Test]
    public function aNewOrderBuiltFromAReadOrderWithItsNestedIdsKeptIsLinkedAsNew(): void
    {
        // the top-level ids stripped; each parent_item still carries the item id of the other order's bundle row
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]], Rows::bundleDescription());
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');
        $lamp->getParentItem()->setData('item_id', 500);
        $catalog = $this->createMock(CatalogComponents::class);
        $catalog->expects(self::once())->method('place')->willReturnCallback(
            static fn (Item $row, array $components) => new CatalogMatch(
                [new LinkedComponent($components[0], 9, 'Floor lamp', 9, 'Arc Floor Lamp', 100, 100, 1)],
                BundlePriceType::Dynamic,
                BundleShipmentType::Together,
            ),
        );

        $this->linker($catalog)->link($this->order([$bundle, $lamp]));

        self::assertSame($bundle, $lamp->getParentItem(), 'the copy naming the other order\'s row is replaced');
        self::assertSame('Floor lamp', $bundle->getProductOptions()['bundle_options']['9']['label']);
    }

    #[Test]
    public function aNewComponentIsNotAddedToAStoredBundleRow(): void
    {
        $rows = $this->readBack();
        $extra = Rows::component('lamp-spare', 44, 2, 30, 'trio');

        self::assertSame(
            'The line "lamp-spare" names the bundle "trio" by SKU, but that bundle row is already stored and cannot take a new line; send the line with a new bundle row.',
            $this->refusal([...$rows, $extra]),
        );
        self::assertNull($rows[0]->getProductOptions());
        self::assertNotSame($rows[0], $extra->getParentItem());
    }

    #[Test]
    public function aNewComponentIsNotAddedToAStoredBundleRowItsStoredComponentsPointAt(): void
    {
        // loaded from the database, the stored component points at the bundle row on the order; the new
        // component names it by SKU through a copy, as the web API builds one
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $bundle->setData('item_id', 500);
        $lamp = Rows::item(['item_id' => 501, 'sku' => 'lamp', 'product_id' => 40, 'qty_ordered' => 2]);
        $lamp->setData('parent_item', $bundle);
        $extra = Rows::component('lamp-spare', 44, 2, 30, 'trio');

        self::assertSame(
            'The line "lamp-spare" names the bundle "trio" by SKU, but that bundle row is already stored and cannot take a new line; send the line with a new bundle row.',
            $this->refusal([$bundle, $lamp, $extra]),
        );
        self::assertNull($bundle->getProductOptions());
    }

    // ---- a stored bundle posted back

    #[Test]
    public function aStoredBundlePostedBackWithTheChoiceItIsStoredWithIsLeftAsItWas(): void
    {
        $rows = $this->readBack();

        $this->linker($this->catalogNeverAsked(), storedRows: $this->storedTrio())->link($this->order($rows, 77));

        foreach ($rows as $row) {
            self::assertNull($row->getProductOptions(), $row->getSku());
        }
    }

    #[Test]
    #[DataProvider('choicesOtherThanTheStoredOne')]
    public function aStoredBundleRowPostedBackWithAnotherChoiceIsRefused(array $chosen): void
    {
        $rows = $this->readBack();
        $rows[0]->setData('product_option', Rows::bundle('trio', 170, 2, $chosen)->getProductOption());

        self::assertSame(
            'The stored bundle row "trio" (item 500) sends other selections or option quantities than it is stored with. A stored bundle row keeps its choice.',
            $this->refusal($rows, 77, $this->storedTrio()),
        );
    }

    public static function choicesOtherThanTheStoredOne(): array
    {
        return [
            'another selection' => [[[9, [19], 1], [10, [10], 1], [11, [11], 2]]],
            'an option left out' => [[[9, [9], 1], [11, [11], 2]]],
            'an option added' => [[[9, [9], 1], [10, [10], 1], [11, [11], 2], [12, [12], 1]]],
            'another option quantity' => [[[9, [9], 1], [10, [10], 1], [11, [11], 3]]],
        ];
    }

    #[Test]
    public function aStoredBundleRowPostedBackWithoutAChoiceOrWithoutAnOptionQuantityIsLeftAsItWas(): void
    {
        $rows = $this->readBack();
        $rows[0]->setData('product_option', null);
        $withoutQuantities = $this->readBack();
        $withoutQuantities[0]->setData('product_option', Rows::bundle('trio', 170, 2, [[9, [9]], [10, [10]], [11, [11]]])->getProductOption());

        $this->linker($this->catalogNeverAsked(), storedRows: $this->storedTrio())->link($this->order($rows, 77));
        $this->linker($this->catalogNeverAsked(), storedRows: $this->storedTrio())->link($this->order($withoutQuantities, 77));

        self::assertNull($rows[0]->getProductOptions());
        self::assertNull($withoutQuantities[0]->getProductOptions());
    }

    #[Test]
    public function aStoredComponentPostedBackAsAnotherProductIsRefused(): void
    {
        $rows = $this->readBack();
        $rows[1]->setData('product_id', 41);

        self::assertSame(
            'The stored line "lamp" (item 501) sends the product 41, and it is stored as the product 40. A stored line keeps its choice.',
            $this->refusal($rows, 77, $this->storedTrio()),
        );
    }

    #[Test]
    public function aStoredRowThatIsNoPartOfABundleIsNotCompared(): void
    {
        $child = Rows::component('shirt-red-m', 70, 1, 25, 'shirt', parentType: 'configurable');
        $child->setData('item_id', 701);
        $child->setData('product_id', 71);

        $this->linker($this->catalogNeverAsked(), storedRows: [
            701 => ['order_id' => 77, 'product_id' => 70, 'product_type' => 'simple', 'parent_product_type' => 'configurable',
                'chosen' => [], 'chosen_qty' => []],
        ])->link($this->order([$child], 77));

        self::assertNull($child->getProductOptions());
    }

    // ---- refusals

    #[Test]
    public function aComponentNamingABundleNotBeforeItIsRefused(): void
    {
        [$bundle, $lamp] = $this->describedTrio('dynamic', 'together');

        self::assertSame(
            'The line "lamp" names the bundle "trio", which is not on the order before it.',
            $this->refusal([$lamp, $bundle]),
        );
    }

    #[Test]
    public function aBundleRowThatChoosesNothingIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [], Rows::bundleDescription());
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100));

        self::assertSame('The bundle "trio" names no selections.', $this->refusal([$bundle, $lamp]));
    }

    #[Test]
    public function aSelectionTheBundleRowDoesNotChooseIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]], Rows::bundleDescription());
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 12, 100));

        self::assertSame(
            'The line "lamp" names selection 12 under option 9, which the bundle "trio" does not choose.',
            $this->refusal([$bundle, $lamp]),
        );
    }

    #[Test]
    public function twoLinesNamingOneSelectionAreRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 1, [[9, [9]]], Rows::bundleDescription());
        $one = Rows::component('lamp', 40, 1, 100, 'trio', Rows::componentDescription(9, 9, 100));
        $two = Rows::component('lamp', 40, 1, 100, 'trio', Rows::componentDescription(9, 9, 100));

        self::assertSame('Two lines of the bundle "trio" name selection 9.', $this->refusal([$bundle, $one, $two]));
    }

    #[Test]
    public function aChosenSelectionNoLineSellsIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1], [11, [11], 2]], Rows::bundleDescription());
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100));

        self::assertSame(
            'The bundle "trio" chooses selection 11, and no line of it sells it.',
            $this->refusal([$bundle, $lamp]),
        );
    }

    #[Test]
    public function chosenSelectionsNoLineSellsAreRefusedTogether(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, self::CHOSEN, Rows::bundleDescription());
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100));

        self::assertSame(
            'The bundle "trio" chooses the selections 10, 11, and no line of it sells them.',
            $this->refusal([$bundle, $lamp]),
        );
    }

    #[Test]
    public function aQuantityThatIsNotAboveZeroIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9]]], Rows::bundleDescription());
        $lamp = Rows::component('lamp', 40, 0, 100, 'trio', Rows::componentDescription(9, 9, 100));
        $noBundles = Rows::bundle('trio', 170, 0, [[9, [9]]], Rows::bundleDescription());

        self::assertSame('The line "lamp" of the bundle "trio" is ordered in quantity 0.', $this->refusal([$bundle, $lamp]));
        self::assertSame(
            'The bundle "trio" is ordered in quantity 0.',
            $this->refusal([$noBundles, Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100))]),
        );
    }

    #[Test]
    public function aQuantityPerBundleOtherThanTheStatedOptionQtyIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[11, [11], 1]], Rows::bundleDescription());
        $sconce = Rows::component('sconce', 62, 4, 20, 'trio', Rows::componentDescription(11, 11, 20));

        self::assertSame(
            'The line "sconce" sells 2 per bundle, and the bundle "trio" states 1.',
            $this->refusal([$bundle, $sconce]),
        );
    }

    #[Test]
    public function aRefusedBundleLeavesItsComponentsUnlinked(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1], [11, [11], 2]], Rows::bundleDescription());
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 9, 100));
        $copy = $lamp->getParentItem();

        $this->refusal([$bundle, $lamp]);

        self::assertSame($copy, $lamp->getParentItem());
        self::assertNull($bundle->getProductOptions());
    }

    #[Test]
    public function aRefusedBundleLeavesTheBundlesBeforeItUnlinkedToo(): void
    {
        [$first, $lamp, $table, $sconce] = $this->describedTrio('dynamic', 'together');
        $second = Rows::bundle('trio', 170, 2, [[9, [9], 1]], Rows::bundleDescription());
        $stray = Rows::component('lamp', 40, 2, 100, 'trio', Rows::componentDescription(9, 12, 100));

        $this->refusal([$first, $lamp, $table, $sconce, $second, $stray]);

        self::assertNull($first->getProductOptions());
        self::assertNotSame($first, $lamp->getParentItem());
    }

    #[Test]
    #[DataProvider('catalogFailures')]
    public function aCatalogFailureOnTheSecondBundleLeavesTheFirstUnlinked(Exception $failure): void
    {
        $first = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');
        $copy = $lamp->getParentItem();
        $second = Rows::bundle('pair', 180, 1, [[1, [101], 1]]);
        $chair = Rows::component('chair', 50, 1, 30, 'pair');
        $catalog = $this->createMock(CatalogComponents::class);
        $catalog->expects(self::exactly(2))->method('place')->willReturnCallback(
            static fn (Item $row, array $components) => $row === $first
                ? new CatalogMatch(
                    [new LinkedComponent($components[0], 9, 'Floor lamp', 9, 'Arc Floor Lamp', 100, 100, 1)],
                    BundlePriceType::Dynamic,
                    BundleShipmentType::Together,
                )
                : throw $failure,
        );

        try {
            $this->linker($catalog)->link($this->order([$first, $lamp, $second, $chair]));
            self::fail('the order was not refused');
        } catch (Exception $e) {
            self::assertSame($failure, $e);
        }

        self::assertNull($first->getProductOptions());
        self::assertSame($copy, $lamp->getParentItem());
        self::assertNull($lamp->getProductOptions());
    }

    public static function catalogFailures(): array
    {
        return [
            'a refusal' => [new LocalizedException(__('The bundle "pair" names the selection 101, which the catalog does not hold for it.'))],
            'an error reading the catalog' => [new RuntimeException('connection lost')],
        ];
    }

    // ---- helpers

    /**
     * @return Item[] the bundle row, then the floor lamp, the table lamp and the sconce
     */
    private function describedTrio(string $priceType, string $shipmentType, ?float $componentPrice = null): array
    {
        $bundle = Rows::bundle('trio', 170, 2, self::CHOSEN, Rows::bundleDescription($priceType, $shipmentType));
        return [
            $bundle,
            Rows::component('lamp', 40, 2, $componentPrice ?? 100, 'trio', Rows::componentDescription(9, 9, 100)),
            Rows::component('table', 43, 2, $componentPrice ?? 60, 'trio', Rows::componentDescription(10, 10, 60)),
            Rows::component('sconce', 62, 4, $componentPrice ?? 20, 'trio', Rows::componentDescription(11, 11, 20)),
        ];
    }

    // ---- the rows' virtual flag

    #[Test]
    public function aVirtualPartIsStoredVirtualWhateverTheClientPosted(): void
    {
        // the warranty (product 62) is virtual; the client posted every row as shippable
        [$bundle, $lamp, $table, $warranty] = $this->describedTrio('dynamic', 'together');
        foreach ([$bundle, $lamp, $table, $warranty] as $row) {
            $row->setData('is_virtual', 0);
        }

        $this->linker($this->catalogNeverAsked(), [40 => false, 43 => false, 62 => true])
            ->link($this->order([$bundle, $lamp, $table, $warranty]));

        self::assertSame(1, $warranty->getIsVirtual(), 'the virtual part never ships');
        self::assertSame(0, $lamp->getIsVirtual());
        self::assertSame(0, $table->getIsVirtual());
        self::assertSame(0, $bundle->getIsVirtual(), 'a bundle with a part that ships is not virtual');
    }

    #[Test]
    public function aShippablePartPostedAsVirtualIsStoredShippable(): void
    {
        [$bundle, $lamp, $table, $sconce] = $this->describedTrio('fixed', 'separately', componentPrice: 0.0);
        foreach ([$bundle, $lamp, $table, $sconce] as $row) {
            $row->setData('is_virtual', 1);
        }

        $this->linker($this->catalogNeverAsked(), [40 => false, 43 => false, 62 => false])
            ->link($this->order([$bundle, $lamp, $table, $sconce]));

        foreach ([$bundle, $lamp, $table, $sconce] as $row) {
            self::assertSame(0, $row->getIsVirtual(), $row->getSku());
        }
    }

    #[Test]
    public function aBundleOfVirtualPartsIsVirtualItself(): void
    {
        [$bundle, $lamp, $table, $sconce] = $this->describedTrio('dynamic', 'together');

        $this->linker($this->catalogNeverAsked(), [40 => true, 43 => true, 62 => true])
            ->link($this->order([$bundle, $lamp, $table, $sconce]));

        foreach ([$bundle, $lamp, $table, $sconce] as $row) {
            self::assertSame(1, $row->getIsVirtual(), $row->getSku());
        }
    }

    #[Test]
    public function anUndescribedBundleTakesItsVirtualFlagsFromTheCatalogToo(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, self::CHOSEN);
        $warranty = Rows::component('warranty', 62, 2, 20, 'trio');
        $warranty->setData('is_virtual', 0);

        $this->linker($this->catalogOfADynamicBundleShippedTogether(), [62 => true])->link($this->order([$bundle, $warranty]));

        self::assertSame(1, $warranty->getIsVirtual());
        self::assertSame(1, $bundle->getIsVirtual());
    }

    #[Test]
    public function aPartTheCatalogNoLongerHoldsKeepsWhatWasPosted(): void
    {
        [$bundle, $lamp, $table, $sconce] = $this->describedTrio('dynamic', 'together');
        $bundle->setData('is_virtual', 0);
        $lamp->setData('is_virtual', 1);
        $table->setData('is_virtual', 0);

        // the lamp (40) is gone; the table and the sconce are virtual
        $this->linker($this->catalogNeverAsked(), [43 => true, 62 => true])->link($this->order([$bundle, $lamp, $table, $sconce]));

        self::assertSame(1, $lamp->getIsVirtual(), 'kept as posted');
        self::assertSame(1, $table->getIsVirtual());
        self::assertSame(1, $bundle->getIsVirtual(), 'every part is virtual, the one that is gone as posted');
    }

    #[Test]
    public function aPartTheCatalogNoLongerHoldsCountsAsPostedForItsBundleRow(): void
    {
        // the lamp (40) is gone and was posted shippable; the bundle row was posted virtual
        [$bundle, $lamp, $table, $sconce] = $this->describedTrio('dynamic', 'together');
        $bundle->setData('is_virtual', 1);
        $lamp->setData('is_virtual', 0);

        $this->linker($this->catalogNeverAsked(), [43 => true, 62 => true])->link($this->order([$bundle, $lamp, $table, $sconce]));

        self::assertSame(0, $lamp->getIsVirtual());
        self::assertSame(0, $bundle->getIsVirtual());
    }

    #[Test]
    #[DataProvider('ordersAndTheirRows')]
    public function aNewOrderIsVirtualWhenEveryRowNotUnderAnotherIs(array $virtualByProductId, ?int $mugIsVirtual, ?int $entityId, ?int $orderIsVirtual): void
    {
        [$bundle, $lamp, $table, $sconce] = $this->describedTrio('dynamic', 'together');
        $mug = Rows::item(['sku' => 'mug', 'product_id' => 80, 'qty_ordered' => 1, 'is_virtual' => $mugIsVirtual]);
        $child = Rows::component('shirt-red-m', 70, 1, 25, 'shirt', parentType: 'configurable');
        $child->setData('is_virtual', 0);
        $order = $this->order([$bundle, $lamp, $table, $sconce, $mug, $child], $entityId);
        $set = [];
        $order->method('setIsVirtual')->willReturnCallback(static function (int $isVirtual) use (&$set, $order) {
            $set[] = $isVirtual;
            return $order;
        });

        $this->linker($this->catalogNeverAsked(), $virtualByProductId)->link($order);

        self::assertSame($orderIsVirtual === null ? [] : [$orderIsVirtual], $set);
    }

    public static function ordersAndTheirRows(): array
    {
        $virtualParts = [40 => true, 43 => true, 62 => true];
        return [
            'every row virtual; the configurable child is not counted' => [$virtualParts, 1, null, 1],
            'a shippable row' => [$virtualParts, 0, null, 0],
            'a shippable part makes the bundle row and the order shippable' => [[40 => false, 43 => true, 62 => true], 1, null, 0],
            'a row that does not say' => [$virtualParts, null, null, null],
            'a stored order' => [$virtualParts, 1, 77, null],
        ];
    }

    #[Test]
    public function aBundleWithAPartGoneIsStillShippableWhenAnotherPartShips(): void
    {
        [$bundle, $lamp, $table, $sconce] = $this->describedTrio('dynamic', 'together');
        $bundle->setData('is_virtual', 1);

        $this->linker($this->catalogNeverAsked(), [43 => false, 62 => true])->link($this->order([$bundle, $lamp, $table, $sconce]));

        self::assertSame(0, $bundle->getIsVirtual());
        self::assertNull($lamp->getIsVirtual(), 'the part the catalog no longer holds is left as posted');
    }

    #[Test]
    public function anOrderPostedBackKeepsTheVirtualFlagsItWasStoredWith(): void
    {
        $rows = $this->readBack();
        foreach ($rows as $row) {
            $row->setData('is_virtual', 0);
        }

        $this->linker($this->catalogNeverAsked(), [40 => true, 43 => true, 62 => true])->link($this->order($rows, 77));

        foreach ($rows as $row) {
            self::assertSame(0, $row->getIsVirtual(), $row->getSku());
        }
    }

    #[Test]
    public function aRefusedBundleLeavesTheVirtualFlagsAsPosted(): void
    {
        [$first, $lampA, $tableA, $sconceA] = $this->describedTrio('dynamic', 'together');
        $second = Rows::bundle('trio', 170, 2, [[9, [9], 1]], Rows::bundleDescription());
        $stray = Rows::component('sconce', 62, 2, 20, 'trio', Rows::componentDescription(11, 11, 20));
        $sconceA->setData('is_virtual', 0);

        try {
            $this->linker($this->catalogNeverAsked(), [40 => true, 43 => true, 62 => true])
                ->link($this->order([$first, $lampA, $tableA, $sconceA, $second, $stray]));
            self::fail('the order was not refused');
        } catch (LocalizedException) {
        }

        self::assertSame(0, $sconceA->getIsVirtual());
        self::assertNull($first->getIsVirtual());
    }

    // A stored web order as GET /V1/orders/:id returns it and the web API deserializes it when it is posted
    // back: every row carries its item id, each component its parent_item_id and a separate parent_item
    // object with the bundle row's id, the bundle row its chosen selections and the two types the read
    // returns, and no component carries a description. No row carries product options: they are not on the
    // order item's interface, so the web API takes none.
    private function readBack(): array
    {
        $bundle = Rows::bundle('trio', 170, 2, self::CHOSEN, Rows::bundleDescription());
        $bundle->setData('item_id', 500);
        $rows = [$bundle];
        foreach ([['lamp', 40, 2, 100], ['table', 43, 2, 60], ['sconce', 62, 4, 20]] as $index => [$sku, $productId, $qty, $price]) {
            $component = Rows::component($sku, $productId, $qty, $price, 'trio');
            $component->setData('item_id', 501 + $index);
            $component->setData('parent_item_id', 500);
            $component->getParentItem()->setData('item_id', 500);
            $rows[] = $component;
        }
        return $rows;
    }

    /**
     * The rows of readBack() as the database holds them.
     *
     * @return array<int, array<string, mixed>>
     */
    private function storedTrio(): array
    {
        $rows = [500 => ['order_id' => 77, 'product_id' => 170, 'product_type' => 'bundle', 'parent_product_type' => '',
            'chosen' => [9 => [9], 10 => [10], 11 => [11]], 'chosen_qty' => [9 => 1, 10 => 1, 11 => 2]]];
        foreach ([501 => 40, 502 => 43, 503 => 62] as $itemId => $productId) {
            $rows[$itemId] = ['order_id' => 77, 'product_id' => $productId, 'product_type' => 'simple',
                'parent_product_type' => 'bundle', 'chosen' => [], 'chosen_qty' => []];
        }
        return $rows;
    }

    private function catalogOfADynamicBundleShippedTogether(): CatalogComponents
    {
        $catalog = $this->createMock(CatalogComponents::class);
        $catalog->expects(self::once())->method('place')->willReturnCallback(
            static fn (Item $row, array $components) => new CatalogMatch(
                [new LinkedComponent($components[0], 9, 'Floor lamp', 9, 'Arc Floor Lamp', 100, 100, 1)],
                BundlePriceType::Dynamic,
                BundleShipmentType::Together,
            ),
        );
        return $catalog;
    }

    /**
     * @return array<int, int|float|null> the `option_qty` of each posted option, by option id
     */
    private function postedOptionQuantities(Item $bundle): array
    {
        $quantities = [];
        foreach ($bundle->getProductOption()->getExtensionAttributes()->getBundleOptions() as $option) {
            $quantities[$option->getOptionId()] = $option->getOptionQty();
        }
        return $quantities;
    }

    private function catalogNeverAsked(): CatalogComponents
    {
        $catalog = $this->createMock(CatalogComponents::class);
        $catalog->expects(self::never())->method('place');
        return $catalog;
    }

    /**
     * @param Item[] $items
     * @param array<int, array<string, mixed>> $storedRows the rows the database holds, by item id
     */
    private function refusal(array $items, ?int $entityId = null, array $storedRows = []): string
    {
        try {
            $this->linker($this->catalogNeverAsked(), storedRows: $storedRows)->link($this->order($items, $entityId));
        } catch (LocalizedException $e) {
            return $e->getMessage();
        }
        self::fail('the order was not refused');
    }
}
