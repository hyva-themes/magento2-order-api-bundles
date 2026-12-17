<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Exception\BundleRefusedException;
use Hyva\OrderApiBundles\Model\ChosenSelectionsReader;
use Hyva\OrderApiBundles\Test\Unit\Fixture\Rows;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a bundle row chose: each option once, each selection once. Magento's own conversion of the row's
 * `bundle_options` to a buy request adds up repeated entries, so a choice that names an option or a selection
 * twice would be stored as one thing on the bundle row and another on its components.
 */
class ChosenSelectionsReaderTest extends TestCase
{
    #[Test]
    public function eachOptionWithItsSelectionsAndItsStatedQuantityIsRead(): void
    {
        $chosen = (new ChosenSelectionsReader())->read(Rows::bundle('trio', 170, 2, [[9, [9], 1], [10, [12, 10]], [11, [11], 2]]));

        self::assertSame([9, 10, 11], $chosen->optionIds());
        self::assertSame([9, 12, 10, 11], $chosen->selectionIds());
        self::assertSame(2.0, $chosen->statedQtyPerBundle(11));
        self::assertNull($chosen->statedQtyPerBundle(10), 'an option with several selections states none');
    }

    #[Test]
    public function anOptionWithoutSelectionsIsLeftOut(): void
    {
        $chosen = (new ChosenSelectionsReader())->read(Rows::bundle('trio', 170, 2, [[8, []], [9, [9], 1]]));

        self::assertSame([9], $chosen->optionIds());
    }

    #[Test]
    public function aStoredRowIsReadAsTheOrderReadGivesItBackWithEmptyValuesLeftOut(): void
    {
        // as Magento's bundle option processor rebuilds a checkout row's choice from its stored buy request:
        // ids as strings, an empty value beside a selection, an option of empty values only
        $posted = (new ChosenSelectionsReader())->readPostedBack(
            Rows::bundle('trio', 170, 2, [[12, ['14', '', '13'], 1], [9, ['9'], 2], [10, ['', ''], 1]]),
        );

        self::assertSame(['chosen' => [9 => [9], 12 => [13, 14]], 'chosen_qty' => [12 => 1, 9 => 2]], $posted);
    }

    #[Test]
    #[DataProvider('choicesThatNameAThingTwice')]
    public function aChoiceThatNamesAnOptionOrASelectionTwiceIsRefused(array $chosen, string $reasonCode, string $refusal): void
    {
        try {
            (new ChosenSelectionsReader())->read(Rows::bundle('trio', 170, 2, $chosen));
            self::fail('the bundle was not refused');
        } catch (BundleRefusedException $e) {
            self::assertSame($reasonCode, $e->getReason()->value);
            self::assertSame($refusal, $e->getMessage());
        }
    }

    public static function choicesThatNameAThingTwice(): array
    {
        return [
            'an option twice' => [
                [[9, [21], 1], [9, [22], 1]],
                'option_chosen_twice',
                'The bundle "trio" sends option 9 twice in bundle_options. Send each option once.',
            ],
            'an option twice, once without selections' => [
                [[9, []], [9, [22], 1]],
                'option_chosen_twice',
                'The bundle "trio" sends option 9 twice in bundle_options. Send each option once.',
            ],
            'a selection twice under its option' => [
                [[9, [21, 21]]],
                'selection_chosen_twice',
                'The bundle "trio" chooses selection 21 twice in bundle_options. Send each selection once, under its own option.',
            ],
            'a selection under two options' => [
                [[9, [21], 1], [11, [21], 1]],
                'selection_chosen_twice',
                'The bundle "trio" chooses selection 21 twice in bundle_options. Send each selection once, under its own option.',
            ],
        ];
    }
}
