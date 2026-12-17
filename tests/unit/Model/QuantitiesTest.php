<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Exception\BundleRefusedException;
use Hyva\OrderApiBundles\Model\Quantities;
use Hyva\OrderApiBundles\Test\Unit\Fixture\Rows;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Quantities are taken at the 4 decimals Magento stores and compared exactly.
 */
class QuantitiesTest extends TestCase
{
    #[Test]
    #[DataProvider('quantitiesThatCanBeStored')]
    public function aQuantityPerBundleThatCanBeStoredIsWorkedOut(float $bundles, float $ordered, bool $decimal, float $perBundle): void
    {
        $component = Rows::component('rope-m', 60, $ordered, 4, 'rope');
        $component->setData('is_qty_decimal', $decimal);

        self::assertSame($perBundle, (new Quantities())->perBundle(Rows::bundle('rope', 190, $bundles, [[3, [31]]]), $component));
    }

    public static function quantitiesThatCanBeStored(): array
    {
        return [
            'whole' => [2, 4, false, 2.0],
            '1.5 m per bundle' => [2, 3, true, 1.5],
            '0.25 m per bundle' => [4, 1, true, 0.25],
            'a float that is not exact' => [3, 0.45, true, 0.15],
            'the fourth decimal' => [1, 1.0001, true, 1.0001],
        ];
    }

    #[Test]
    #[DataProvider('quantitiesThatCannotBeStored')]
    public function aQuantityThatCannotBeStoredIsRefused(float $bundles, bool $decimalBundles, float $ordered, bool $decimal, string $reasonCode): void
    {
        $bundle = Rows::bundle('rope', 190, $bundles, [[3, [31]]]);
        $bundle->setData('is_qty_decimal', $decimalBundles);
        $component = Rows::component('rope-m', 60, $ordered, 4, 'rope');
        $component->setData('is_qty_decimal', $decimal);

        try {
            (new Quantities())->perBundle($bundle, $component);
            self::fail('the quantity was not refused');
        } catch (BundleRefusedException $e) {
            self::assertSame($reasonCode, $e->getReason()->value);
        }
    }

    public static function quantitiesThatCannotBeStored(): array
    {
        return [
            'part of a bundle' => [1.5, false, 3, false, 'bundle_qty_not_whole'],
            'bundles that are 0 at 4 decimals' => [0.00001, true, 1, false, 'bundle_qty_not_positive'],
            'a line that is 0 at 4 decimals' => [1, false, 0.00001, true, 'qty_per_bundle_not_positive'],
            'a fifth decimal per bundle' => [2, false, 0.0001, true, 'qty_per_bundle_too_precise'],
            'a part per bundle in units' => [2, false, 3, false, 'qty_per_bundle_not_whole'],
        ];
    }

    #[Test]
    public function aBundleRowSoldInDecimalsMayOrderPartOfABundle(): void
    {
        $bundle = Rows::bundle('rope', 190, 1.5, [[3, [31]]]);
        $bundle->setData('is_qty_decimal', true);

        self::assertSame(2.0, (new Quantities())->perBundle($bundle, Rows::component('rope-m', 60, 3, 4, 'rope')));
    }

    #[Test]
    public function quantitiesAreTheSameOnlyAtTheSameFourDecimals(): void
    {
        $quantities = new Quantities();

        self::assertFalse($quantities->same(1.0001, 1.0));
        self::assertTrue($quantities->same(0.1 + 0.2, 0.3));
        self::assertTrue($quantities->same(1.00004, 1.0));
    }
}
