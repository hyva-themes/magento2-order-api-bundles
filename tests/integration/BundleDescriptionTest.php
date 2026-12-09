<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Integration;

use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Sales\Api\OrderManagementInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What a described sale is worth when the catalog no longer agrees with it, and the cases the proof did
 * not cover: a description left incomplete, a discount, a cancellation, and a fixed-price bundle as the
 * catalog defines it.
 */
class BundleDescriptionTest extends BundleStoreCase
{
    private const GONE = 99999999;

    /**
     * A sale made before the catalog changed reaches the store after it: one of its selections is no
     * longer in the catalog (an id the catalog never held stands in for one removed), the sconce is
     * sold two per bundle where the catalog now says one, and the sale ships the other way than the
     * catalog's bundle does now. The order is linked as sold and runs its course.
     */
    public function test_a_described_sale_is_linked_as_sold_whatever_the_catalog_says_now(): void
    {
        $catalogShipsSeparately = $this->bundle['shipment_type'] === AbstractType::SHIPMENT_SEPARATELY;
        $shipsSeparately = !$catalogShipsSeparately;
        $description = $this->description(true, $shipsSeparately);
        $description['components'][1]['bundle_selection_id'] = self::GONE;
        $payload = $this->payload(true, true, 1, $description);
        $payload['items'][0]['product_option']['extension_attributes']['bundle_options'][1]['option_selections'] = [self::GONE];

        $orderId = $this->post($payload);

        $rows = $this->rows($orderId);
        $bundleItemId = (int) $rows[self::BUNDLE_SKU]['item_id'];
        $options = $this->options($rows[self::BUNDLE_SKU]);
        $this->expect('shipment type as sold', $shipsSeparately ? 1 : 0, $options['shipment_type'] ?? 'missing');
        $table = $this->bundle['components'][1];
        $sconce = $this->bundle['components'][2];
        $this->expect('the table lamp: linked', $bundleItemId, (int) $rows[$table['sku']]['parent_item_id']);
        $this->expect(
            'the table lamp: its selection as sold',
            [self::GONE],
            $this->options($rows[$table['sku']])['info_buyRequest']['bundle_option'][$table['option_id']] ?? null,
        );
        $this->expect(
            'the sconce: two per bundle, as sold',
            2.0,
            (float) (json_decode((string) ($this->options($rows[$sconce['sku']])['bundle_selection_attributes'] ?? 'null'), true)['qty'] ?? -1),
        );

        $this->expectMoney('invoice', 400.0, 84.0, $this->document('sales_invoice', $this->invoice($orderId)));
        $this->ship($orderId);
        $memo = $this->refund($orderId, [], $this->componentItemIds($orderId));
        $this->expectMoney('credit memo', 400.0, 84.0, $this->document('sales_creditmemo', $memo));
        $this->expect('order state', 'closed', $this->document('sales_order', $orderId)['state']);
        foreach ($this->bundle['components'] as $component) {
            $this->expect($component['sku'] . ': back on the shelf', self::STOCK_BEFORE, $this->physicalQty($component['sku']));
            if ($this->inventoryInstalled()) {
                $this->expect($component['sku'] . ': reservations', 0.0, $this->reservationSum($orderId, $component['sku']));
            }
        }
        self::assertSame([], $this->differences);
    }

    public function test_a_bundle_described_in_part_is_refused_naming_what_is_missing(): void
    {
        $description = $this->description(true, false);
        unset($description['bundle']['bundle_shipment_type']);
        $before = $this->ordersPlaced();

        $refusal = $this->refusal(fn () => $this->post($this->payload(true, true, 1, $description)));

        self::assertStringContainsString('is described in part', $refusal);
        self::assertStringContainsString(sprintf('the bundle row "%s": bundle_shipment_type', self::BUNDLE_SKU), $refusal);
        self::assertSame($before, $this->ordersPlaced(), 'the refused order is not stored');
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function priceTypes(): array
    {
        return ['dynamic price' => [true], 'fixed price' => [false]];
    }

    /**
     * 20 off the money rows of the bundle: the floor lamp's row on a dynamic-price bundle, the bundle row
     * on a fixed-price one. Tax is on what is left. The order is 400 - 20 + 79.80 = 459.80.
     */
    #[DataProvider('priceTypes')]
    public function test_a_discount_on_a_bundle_is_invoiced_and_refunded_as_placed(bool $pricedOnChildren): void
    {
        $payload = $this->payload($pricedOnChildren, true, 1, $this->description($pricedOnChildren, false));
        $at = $pricedOnChildren ? 1 : 0;
        $row = &$payload['items'][$at];
        $row['discount_amount'] = 20.0;
        $row['base_discount_amount'] = 20.0;
        $row['tax_amount'] = round(($row['row_total'] - 20.0) * self::TAX_PERCENT / 100, 2);
        $row['base_tax_amount'] = $row['tax_amount'];
        unset($row);
        $tax = 79.8;
        $payload['discount_amount'] = -20.0;
        $payload['base_discount_amount'] = -20.0;
        $payload['tax_amount'] = $tax;
        $payload['base_tax_amount'] = $tax;
        $payload['grand_total'] = 400.0 - 20.0 + $tax;
        $payload['base_grand_total'] = $payload['grand_total'];

        $orderId = $this->post($payload);

        $invoice = $this->document('sales_invoice', $this->invoice($orderId));
        $this->expect('invoice: discount', -20.0, (float) $invoice['discount_amount']);
        $this->expect('invoice: tax', $tax, (float) $invoice['tax_amount']);
        $this->expect('invoice: grand total', 459.8, (float) $invoice['grand_total']);
        $this->ship($orderId);
        $memo = $this->document('sales_creditmemo', $this->refund($orderId, [], $this->componentItemIds($orderId)));
        $this->expect('credit memo: discount', -20.0, (float) $memo['discount_amount']);
        $this->expect('credit memo: grand total', 459.8, (float) $memo['grand_total']);
        $this->expect('order state', 'closed', $this->document('sales_order', $orderId)['state']);
        self::assertSame([], $this->differences);
    }

    /**
     * An order canceled before anything shipped gives back what it held: the reservation of every
     * component on Magento Inventory, the stock itself without it.
     */
    public function test_a_canceled_bundle_order_gives_back_its_components(): void
    {
        $orderId = $this->postDescribed(true, false);

        self::assertTrue(self::$objectManager->create(OrderManagementInterface::class)->cancel($orderId));

        $this->expect('order state', 'canceled', $this->document('sales_order', $orderId)['state']);
        foreach ($this->bundle['components'] as $component) {
            if ($this->inventoryInstalled()) {
                $this->expect($component['sku'] . ': reservations after the cancellation', 0.0, $this->reservationSum($orderId, $component['sku']));
                $this->expect($component['sku'] . ': on the shelf', self::STOCK_BEFORE, $this->physicalQty($component['sku']));
            } else {
                $this->expect($component['sku'] . ': stock after the cancellation', self::STOCK_BEFORE, $this->physicalQty($component['sku']));
            }
        }
        self::assertSame([], $this->differences);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function described(): array
    {
        return ['described' => [true], 'undescribed' => [false]];
    }

    /**
     * A fixed-price bundle as the catalog defines it, every option with its first selection in the
     * catalog's quantity and the bundle at 300: described, and undescribed so the catalog's own price type
     * and selection prices are read. Skipped on a store without such a bundle.
     */
    #[DataProvider('described')]
    public function test_a_fixed_price_bundle_from_the_catalog_runs_its_course(bool $describe): void
    {
        $sku = getenv('BUNDLE_FIXED_SKU') ?: 'bundle-nook-corner';
        if (!$this->catalogHolds($sku)) {
            self::markTestSkipped(sprintf('the catalog holds no %s', $sku));
        }
        $this->useBundle($sku);
        self::assertSame(1, $this->bundle['price_type'], $sku . ' is a fixed-price bundle in the catalog');
        $shipsSeparately = $this->bundle['shipment_type'] === AbstractType::SHIPMENT_SEPARATELY;
        $description = $describe ? $this->description(false, $shipsSeparately) : null;

        $orderId = $this->post($this->payload(false, true, 1, $description, 300.0));

        $rows = $this->rows($orderId);
        $options = $this->options($rows[$sku]);
        $this->expect('bundle row: product_calculations', 1, $options['product_calculations'] ?? 'missing');
        $this->expect('bundle row: options listed', count($this->bundle['components']), count($options['bundle_options'] ?? []));
        foreach ($this->bundle['components'] as $component) {
            $this->expect($component['sku'] . ': linked', (int) $rows[$sku]['item_id'], (int) $rows[$component['sku']]['parent_item_id']);
        }
        $this->expectMoney('invoice', 600.0, 126.0, $this->document('sales_invoice', $this->invoice($orderId)));
        $this->ship($orderId);
        $memo = $this->refund($orderId, [], $this->componentItemIds($orderId));
        $this->expectMoney('credit memo', 600.0, 126.0, $this->document('sales_creditmemo', $memo));
        $this->expect('order state', 'closed', $this->document('sales_order', $orderId)['state']);
        foreach ($this->bundle['components'] as $component) {
            $this->expect($component['sku'] . ': back on the shelf', self::STOCK_BEFORE, $this->physicalQty($component['sku']));
        }
        self::assertSame([], $this->differences);
    }

    private function catalogHolds(string $sku): bool
    {
        $connection = $this->connection();
        return (bool) $connection->fetchOne(
            $connection->select()->from($this->table('catalog_product_entity'), ['entity_id'])
                ->where('sku = ?', $sku)->where('type_id = ?', 'bundle')
        );
    }
}
