<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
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
use Hyva\OrderApiBundles\Test\Unit\Fixture\BundleOrderTestCase;
use Hyva\OrderApiBundles\Test\Unit\Fixture\Rows;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\Attributes\Test;

/**
 * An undescribed bundle, placed against the catalog as it is when the order arrives.
 */
class CatalogComponentsTest extends BundleOrderTestCase
{
    #[Test]
    public function aDynamicBundleTakesItsTypesFromTheProductAndItsPricesFromTheRows(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1], [11, [11], 2]]);
        $sconce = Rows::component('sconce', 62, 4, 20, 'trio');
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        $match = $this->catalog(priceType: 0, shipmentType: 1)->place($bundle, [$sconce, $lamp], $this->chosen($bundle), 1.0, 1);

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
    public function aFixedBundleListsTheCatalogsSelectionPrices(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 0, 'trio');

        $match = $this->catalog(priceType: 1, shipmentType: 0, selectionPrice: 85.0)->place($bundle, [$lamp], $this->chosen($bundle), 1.0, 1);

        self::assertSame(BundlePriceType::Fixed, $match->priceType);
        self::assertSame(BundleShipmentType::Together, $match->shipmentType);
        self::assertSame(85.0, $match->components[0]->unitPrice);
        self::assertSame(85.0, $match->components[0]->listedUnitPrice);
    }

    #[Test]
    public function aFixedBundleListsTheCatalogsBasePricesInTheOrdersCurrency(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 0, 'trio');

        $match = $this->catalog(priceType: 1, selectionPrice: 85.0)->place($bundle, [$lamp], $this->chosen($bundle), 1.2, 1);

        self::assertSame(85.0, $match->components[0]->unitPrice, 'the selection attributes keep the base price, as checkout does');
        self::assertEqualsWithDelta(102.0, $match->components[0]->listedUnitPrice, 0.00001, 'the bundle row lists it in the order currency');
    }

    #[Test]
    public function aDynamicBundleListsThePostedPricesUnconverted(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 120, 'trio');

        $match = $this->catalog(priceType: 0)->place($bundle, [$lamp], $this->chosen($bundle), 1.2, 1);

        self::assertSame([120.0, 120.0], [$match->components[0]->unitPrice, $match->components[0]->listedUnitPrice]);
    }

    #[Test]
    public function theCatalogIsReadInTheOrdersStoreView(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        $this->catalog()->place($bundle, [$lamp], $this->chosen($bundle), 1.0, 3);

        self::assertSame(['start 3', 'product in store 3', 'stop'], $this->catalogReads);
    }

    #[Test]
    public function aRequiredOptionTheRowChoosesNothingUnderIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        self::assertSame(
            'The bundle "trio" chooses nothing under the required option 11.',
            $this->refusal(fn () => $this->catalog(required: [9, 11])->place($bundle, [$lamp], $this->chosen($bundle), 1.0, 1)),
        );
        self::assertSame(
            'The bundle "trio" chooses nothing under the required options 11, 12.',
            $this->refusal(fn () => $this->catalog(required: [11, 12])->place($bundle, [$lamp], $this->chosen($bundle), 1.0, 1)),
        );
    }

    #[Test]
    public function everyRequiredOptionChosenIsPlaced(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1], [11, [11], 2]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');
        $sconce = Rows::component('sconce', 62, 4, 20, 'trio');

        $match = $this->catalog(required: [9, 11])->place($bundle, [$lamp, $sconce], $this->chosen($bundle), 1.0, 1);

        self::assertCount(2, $match->components);
    }

    #[Test]
    public function twoSelectionsUnderAnOptionThatTakesOneAreRefused(): void
    {
        // the catalog holds selection 121 under the checkbox option 12; posted under the radio option 9 with 9
        $bundle = Rows::bundle('trio', 170, 1, [[9, [9, 121]]]);
        $lamp = Rows::component('lamp', 40, 1, 100, 'trio');
        $bulb = Rows::component('bulb', 70, 1, 5, 'trio');

        self::assertSame(
            'The bundle "trio" chooses 2 selections under option 9, which takes one.',
            $this->refusal(fn () => $this->catalog()->place($bundle, [$lamp, $bulb], $this->chosen($bundle), 1.0, 1)),
        );
    }

    #[Test]
    public function twoSelectionsUnderCheckboxesArePlaced(): void
    {
        $bundle = Rows::bundle('trio', 170, 1, [[12, [121, 122]]]);
        $warm = Rows::component('bulb-warm', 70, 1, 5, 'trio');
        $cool = Rows::component('bulb-cool', 71, 2, 5, 'trio');

        $match = $this->catalog()->place($bundle, [$warm, $cool], $this->chosen($bundle), 1.0, 1);

        self::assertSame([1.0, 2.0], [$match->components[0]->qtyPerBundle, $match->components[1]->qtyPerBundle]);
    }

    #[Test]
    public function aLineInAnotherQuantityThanTheCatalogFixesIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[11, [11]]]);
        $sconce = Rows::component('sconce', 62, 2, 20, 'trio');

        self::assertSame(
            'The line "sconce" sells 1 per bundle of "trio", and the catalog fixes the quantity of that selection at 2.',
            $this->refusal(fn () => $this->catalog(fixedQty: [11 => 2.0])->place($bundle, [$sconce], $this->chosen($bundle), 1.0, 1)),
        );
    }

    #[Test]
    public function aLineInTheQuantityTheCatalogFixesIsPlaced(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[11, [11]], [9, [9]]]);
        $sconce = Rows::component('sconce', 62, 4, 20, 'trio');
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        // a fixed quantity of 0 is sold as 1 at checkout
        $match = $this->catalog(fixedQty: [11 => 2.0, 9 => 0.0])->place($bundle, [$sconce, $lamp], $this->chosen($bundle), 1.0, 1);

        self::assertCount(2, $match->components);
    }

    #[Test]
    public function aSelectionTheCatalogDoesNotHoldIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1], [10, [10], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        self::assertSame(
            'The bundle "trio" names the selection 10, which the catalog does not hold for it.',
            $this->refusal(fn () => $this->catalog()->place($bundle, [$lamp], $this->chosen($bundle), 1.0, 1)),
        );
    }

    #[Test]
    public function selectionsTheCatalogDoesNotHoldAreRefusedTogether(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1], [10, [10], 1], [12, [12], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');

        self::assertSame(
            'The bundle "trio" names the selections 10, 12, which the catalog does not hold for it.',
            $this->refusal(fn () => $this->catalog()->place($bundle, [$lamp], $this->chosen($bundle), 1.0, 1)),
        );
    }

    #[Test]
    public function selectionsChosenUnderEachOthersOptionsAreRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [11], 1], [11, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');
        $sconce = Rows::component('sconce', 62, 2, 20, 'trio');

        self::assertSame(
            'The bundle "trio" names the selection "lamp-arc-floor" under an option it does not belong to.',
            $this->refusal(fn () => $this->catalog()->place($bundle, [$lamp, $sconce], $this->chosen($bundle), 1.0, 1)),
        );
    }

    #[Test]
    public function aLineInAnotherQuantityThanTheRowStatesIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[11, [11], 1]]);
        $sconce = Rows::component('sconce', 62, 4, 20, 'trio');

        self::assertSame(
            'The bundle "trio" names the selection "sconce-wall-brass", and no line of it sells that product in that quantity.',
            $this->refusal(fn () => $this->catalog()->place($bundle, [$sconce], $this->chosen($bundle), 1.0, 1)),
        );
    }

    #[Test]
    public function aLineThatIsNoChosenSelectionIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $lamp = Rows::component('lamp', 40, 2, 100, 'trio');
        $stray = Rows::component('vase', 99, 2, 10, 'trio');

        self::assertSame(
            'The line "vase" is not one of the selections the bundle "trio" names.',
            $this->refusal(fn () => $this->catalog()->place($bundle, [$lamp, $stray], $this->chosen($bundle), 1.0, 1)),
        );
    }

    #[Test]
    public function aBundleTheCatalogDoesNotHoldIsRefused(): void
    {
        $bundle = Rows::bundle('trio', 170, 2, [[9, [9], 1]]);
        $repository = $this->createMock(ProductRepositoryInterface::class);
        $repository->method('getById')->willThrowException(new NoSuchEntityException());

        self::assertSame(
            'The line "trio" names no bundle the catalog holds. Describe the bundle to place it without the catalog.',
            $this->refusal(fn () => (new CatalogComponents($repository, new Quantities(), $this->storefront()))->place($bundle, [], $this->chosen($bundle), 1.0, 1)),
        );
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
