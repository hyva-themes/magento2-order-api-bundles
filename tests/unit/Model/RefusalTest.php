<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Closure;
use Hyva\OrderApiBundles\Exception\BundleRefusedException;
use Hyva\OrderApiBundles\Model\BundleDescriptionReader;
use Hyva\OrderApiBundles\Model\BundlePriceType;
use Hyva\OrderApiBundles\Model\BundleShipmentType;
use Hyva\OrderApiBundles\Model\CatalogComponents;
use Hyva\OrderApiBundles\Model\ChosenSelectionsReader;
use Hyva\OrderApiBundles\Model\DescribedComponents;
use Hyva\OrderApiBundles\Model\Quantities;
use Hyva\OrderApiBundles\Model\RefusalReason;
use Hyva\OrderApiBundles\Test\Unit\Fixture\BundleOrderTestCase;
use Hyva\OrderApiBundles\Test\Unit\Fixture\Rows;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\State;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Filesystem;
use Magento\Framework\Json\Encoder;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Webapi\ErrorProcessor;
use Magento\Sales\Model\Order\Item;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;

/**
 * Every refusal before the save answers with its sentence as before, plus a code a client can read:
 * `outcome` and a `reason_code` per check in the web API error's parameters.
 */
class RefusalTest extends BundleOrderTestCase
{
    #[Test]
    #[DataProvider('everyRefusal')]
    public function eachCheckRefusesWithItsOwnCodeAndItsValuesByPlaceholder(string $reasonCode, Closure $refuse): void
    {
        $refusal = $this->refusal(fn () => $refuse($this));

        self::assertSame($reasonCode, $refusal->getReason()->value);
        $parameters = $refusal->getParameters();
        self::assertSame('bundle_description_refused', $parameters['outcome']);
        self::assertSame($reasonCode, $parameters['reason_code']);
        preg_match_all('/%(\d+)/', $refusal->getRawMessage(), $placeholders);
        $values = array_diff_key($parameters, ['outcome' => true, 'reason_code' => true]);
        self::assertSame(array_map('intval', $placeholders[1]), array_keys($values), 'one value per placeholder, by its number');
        self::assertContainsOnly('string', $parameters);
        self::assertSame(strtr($refusal->getRawMessage(), $this->byPlaceholder($values)), $refusal->getMessage());
    }

    #[Test]
    public function everyCodeBelongsToOneCheck(): void
    {
        $codes = array_column(self::everyRefusal(), 0);

        self::assertSame(array_unique($codes), $codes);
        self::assertEqualsCanonicalizing(
            array_map(static fn (RefusalReason $reason): string => $reason->value, RefusalReason::cases()),
            $codes,
        );
    }

    #[Test]
    public function theWebApiAnswersTheSentenceAsBeforeWithTheCodeInItsParameters(): void
    {
        $refusal = $this->refusal(fn () => (new Quantities())->perBundle(
            Rows::bundle('rope-kit', 180, 2, [[9, [9], 1]]),
            Rows::component('rope', 41, 3, 10, 'rope-kit'),
        ));

        self::assertSame(
            '{"message":"The line \"%1\" sells %2 per bundle of \"%3\". Send a whole number per bundle, or set is_qty_decimal on the line.",'
            . '"parameters":{"1":"rope","2":"1.5","3":"rope-kit","outcome":"bundle_description_refused","reason_code":"qty_per_bundle_not_whole"}}',
            $this->webApiBody($refusal),
        );
        self::assertSame(
            'The line "rope" sells 1.5 per bundle of "rope-kit". Send a whole number per bundle, or set is_qty_decimal on the line.',
            $refusal->getMessage(),
        );
        self::assertSame($refusal->getMessage(), $refusal->getLogMessage());
    }

    /**
     * @return array<string, array{0: string, 1: Closure(self): mixed}>
     */
    public static function everyRefusal(): array
    {
        $described = static fn (Item $bundle, array $components): array => (new DescribedComponents(new Quantities()))->place(
            $bundle,
            $components,
            (new BundleDescriptionReader())->read($bundle, $components),
            (new ChosenSelectionsReader())->read($bundle),
        );
        $undescribed = static fn (self $test, Item $bundle, array $components): mixed => $test->catalog()->place(
            $bundle,
            $components,
            (new ChosenSelectionsReader())->read($bundle),
            1.0,
            1,
        );
        $trio = static fn (array $description = []): Item => Rows::bundle('trio', 170, 2, [[9, [9], 1]], $description);
        $lamp = static fn (array $description = []): Item => Rows::component('lamp', 40, 2, 100, 'trio', $description);
        $decimal = Rows::component('rope', 41, 1, 10, 'trio');
        $decimal->setData('is_qty_decimal', true);
        $storedTrio = $trio();
        $storedTrio->setData('item_id', 500);

        return [
            'a component before its bundle' => ['bundle_not_on_order', static fn (self $test) => $test->linker()->link(
                $test->order([$lamp(Rows::componentDescription(9, 9, 100)), $trio(Rows::bundleDescription())]),
            )],
            'a component for a stored bundle row' => ['bundle_row_stored', static fn (self $test) => $test->linker()->link(
                $test->order([$storedTrio, Rows::component('lamp-spare', 44, 2, 30, 'trio')]),
            )],
            'a stored bundle row with another choice' => ['choice_changed', static fn (self $test) => $test->linker(storedRows: [
                500 => ['order_id' => 77, 'product_id' => 170, 'product_type' => 'bundle', 'parent_product_type' => '',
                    'chosen' => [9 => [10]], 'chosen_qty' => [9 => 1]],
            ])->link($test->order([$storedTrio], 77))],
            'no selections' => ['no_selections', static fn () => (new ChosenSelectionsReader())->read(Rows::bundle('trio', 170, 2, []))],
            'an option chosen twice' => ['option_chosen_twice', static fn () => (new ChosenSelectionsReader())->read(
                Rows::bundle('trio', 170, 2, [[9, [9], 1], [9, [10], 1]]),
            )],
            'a selection chosen twice' => ['selection_chosen_twice', static fn () => (new ChosenSelectionsReader())->read(
                Rows::bundle('trio', 170, 2, [[9, [9], 1], [11, [9], 1]]),
            )],
            'part of a description' => ['description_incomplete', static fn () => (new BundleDescriptionReader())->read(
                $trio(Rows::bundleDescription()),
                [$lamp(['bundle_option_id' => 9])],
            )],
            'an id of 0' => ['description_value_invalid', static fn () => (new BundleDescriptionReader())->read(
                $trio(Rows::bundleDescription()),
                [$lamp(Rows::componentDescription(0, 9, 100))],
            )],
            'no price type' => ['price_type_invalid', static fn () => (new BundleDescriptionReader())->read(
                $trio(Rows::bundleDescription('cheap')),
                [$lamp(Rows::componentDescription(9, 9, 100))],
            )],
            'no shipment type' => ['shipment_type_invalid', static fn () => (new BundleDescriptionReader())->read(
                $trio(Rows::bundleDescription('dynamic', 'apart')),
                [$lamp(Rows::componentDescription(9, 9, 100))],
            )],
            'a selection not chosen' => ['selection_not_chosen', static fn () => $described(
                $trio(Rows::bundleDescription()),
                [$lamp(Rows::componentDescription(9, 10, 100))],
            )],
            'a selection twice' => ['selection_named_twice', static fn () => $described(
                Rows::bundle('trio', 170, 2, [[9, [9, 10]]], Rows::bundleDescription()),
                [$lamp(Rows::componentDescription(9, 9, 100)), $lamp(Rows::componentDescription(9, 9, 100))],
            )],
            'a chosen selection unsold' => ['chosen_selection_not_sold', static fn () => $described(
                Rows::bundle('trio', 170, 2, [[9, [9], 1], [11, [11], 2]], Rows::bundleDescription()),
                [$lamp(Rows::componentDescription(9, 9, 100))],
            )],
            'another quantity than option_qty' => ['qty_differs_from_option_qty', static fn () => $described(
                Rows::bundle('trio', 170, 2, [[9, [9], 2]], Rows::bundleDescription()),
                [$lamp(Rows::componentDescription(9, 9, 100))],
            )],
            'no bundles' => ['bundle_qty_not_positive', static fn () => (new Quantities())->perBundle(
                Rows::bundle('trio', 170, 0, [[9, [9], 1]]),
                $lamp(),
            )],
            'part of a bundle' => ['bundle_qty_not_whole', static fn () => (new Quantities())->perBundle(
                Rows::bundle('trio', 170, 1.5, [[9, [9], 1]]),
                $lamp(),
            )],
            'a line that is 0 at 4 decimals' => ['qty_per_bundle_not_positive', static fn () => (new Quantities())->perBundle(
                $trio(),
                Rows::component('lamp', 40, 0.00001, 100, 'trio'),
            )],
            'no lines' => ['line_qty_not_positive', static fn () => (new Quantities())->perBundle(
                $trio(),
                Rows::component('lamp', 40, 0, 100, 'trio'),
            )],
            'more than 4 decimals' => ['qty_per_bundle_too_precise', static fn () => (new Quantities())->perBundle(
                Rows::bundle('trio', 170, 3, [[9, [9], 1]]),
                $decimal,
            )],
            'a part per bundle' => ['qty_per_bundle_not_whole', static fn () => (new Quantities())->perBundle(
                $trio(),
                Rows::component('lamp', 40, 3, 100, 'trio'),
            )],
            'no bundle in the catalog' => ['catalog_bundle_not_found', static fn (self $test) => $test->catalogWithoutTheBundle()->place(
                $trio(),
                [],
                (new ChosenSelectionsReader())->read($trio()),
                1.0,
                1,
            )],
            'a selection the catalog lacks' => ['catalog_selection_not_found', static fn (self $test) => $undescribed(
                $test,
                Rows::bundle('trio', 170, 2, [[9, [9], 1], [10, [10], 1]]),
                [$lamp()],
            )],
            'a selection under another option' => ['catalog_selection_under_other_option', static fn (self $test) => $undescribed(
                $test,
                Rows::bundle('trio', 170, 2, [[9, [11], 1], [11, [9], 1]]),
                [$lamp(), Rows::component('sconce', 62, 2, 20, 'trio')],
            )],
            'a selection no line sells' => ['catalog_selection_not_sold', static fn (self $test) => $undescribed(
                $test,
                Rows::bundle('trio', 170, 2, [[11, [11], 1]]),
                [Rows::component('sconce', 62, 4, 20, 'trio')],
            )],
            'a line that is no selection' => ['line_not_a_catalog_selection', static fn (self $test) => $undescribed(
                $test,
                $trio(),
                [$lamp(), Rows::component('vase', 99, 2, 10, 'trio')],
            )],
            'a required option not chosen' => ['required_option_not_chosen', static fn (self $test) => $test->catalog(required: [11])->place(
                $trio(),
                [$lamp()],
                (new ChosenSelectionsReader())->read($trio()),
                1.0,
                1,
            )],
            'two selections under an option that takes one' => ['option_takes_one_selection', static fn (self $test) => $undescribed(
                $test,
                Rows::bundle('trio', 170, 1, [[9, [9, 121]]]),
                [Rows::component('lamp', 40, 1, 100, 'trio'), Rows::component('bulb', 70, 1, 5, 'trio')],
            )],
            'another quantity than the catalog fixes' => ['qty_fixed_by_catalog', static fn (self $test) => $test->catalog(fixedQty: [9 => 2.0])->place(
                $trio(),
                [$lamp()],
                (new ChosenSelectionsReader())->read($trio()),
                1.0,
                1,
            )],
            'another price type than the catalog' => ['price_type_differs_from_catalog', static fn () => (new BundleDescriptionReader())->refuseOtherTypes(
                $trio(['bundle_price_type' => 'fixed']),
                BundlePriceType::Dynamic,
                BundleShipmentType::Together,
            )],
            'another shipment type than the catalog' => ['shipment_type_differs_from_catalog', static fn () => (new BundleDescriptionReader())->refuseOtherTypes(
                $trio(['bundle_shipment_type' => 'separately']),
                BundlePriceType::Dynamic,
                BundleShipmentType::Together,
            )],
        ];
    }

    private function refusal(callable $call): BundleRefusedException
    {
        try {
            $call();
        } catch (BundleRefusedException $e) {
            return $e;
        }
        self::fail('the bundle was not refused');
    }

    /**
     * The body Magento's REST response renders for the exception in production mode.
     */
    private function webApiBody(BundleRefusedException $refusal): string
    {
        $state = $this->createMock(State::class);
        $state->method('getMode')->willReturn(State::MODE_PRODUCTION);
        $processor = new ErrorProcessor(
            $this->createMock(Encoder::class),
            $state,
            $this->createMock(LoggerInterface::class),
            $this->createMock(Filesystem::class),
            new Json(),
        );
        $masked = $processor->maskException($refusal);
        self::assertSame(400, $masked->getHttpCode());
        $body = ['message' => $masked->getMessage()];
        if ($masked->getCode()) {
            $body['code'] = $masked->getCode();
        }
        if ($masked->getDetails()) {
            $body['parameters'] = $masked->getDetails();
        }
        return (new Json())->serialize($body);
    }

    /**
     * @param array<int|string, string> $values
     * @return array<string, string>
     */
    private function byPlaceholder(array $values): array
    {
        $pairs = [];
        foreach ($values as $key => $value) {
            $pairs['%' . $key] = $value;
        }
        return $pairs;
    }

    private function catalogWithoutTheBundle(): CatalogComponents
    {
        $repository = $this->createMock(ProductRepositoryInterface::class);
        $repository->method('getById')->willThrowException(new NoSuchEntityException());
        return new CatalogComponents($repository, new Quantities(), $this->storefront());
    }
}
