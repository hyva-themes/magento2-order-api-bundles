<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Integration;

use Hyva\OrderApiBundles\Model\BundleRowLinker;
use Magento\Catalog\Model\Product\Type\AbstractType;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Sales\Api\OrderRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A bundle posted through the order API, linked by the module, then invoiced, shipped and refunded the
 * way Magento accepts for a bundle of each kind. These are the cases of the proof of November 2026, run
 * against the plugin instead of a linking class called by hand.
 */
class BundleLifecycleTest extends BundleStoreCase
{
    #[DataProvider('bundleKinds')]
    public function testALinkedBundleIsStoredInvoicedShippedAndRefundedAsABundle(
        bool $pricedOnChildren,
        bool $shipsSeparately,
    ): void {
        $orderId = $this->postDescribed($pricedOnChildren, $shipsSeparately);
        $rows = $this->rows($orderId);
        $bundleItemId = (int) $rows[self::BUNDLE_SKU]['item_id'];
        $componentItemIds = [];
        foreach ($this->bundle['components'] as $component) {
            $componentItemIds[] = (int) $rows[$component['sku']]['item_id'];
        }

        // the rows as a checkout order has them
        $bundleOptions = $this->options($rows[self::BUNDLE_SKU]);
        $this->expect('bundle row: parent_item_id', null, $rows[self::BUNDLE_SKU]['parent_item_id']);
        $this->expect('bundle row: options listed', 3, count($bundleOptions['bundle_options'] ?? []));
        $this->expect(
            'bundle row: option ids are strings, as a checkout order has them',
            [true, true, true],
            array_map('is_string', array_column($bundleOptions['bundle_options'] ?? [], 'option_id')),
        );
        $this->expect('bundle row: product_calculations', $pricedOnChildren ? 0 : 1, $bundleOptions['product_calculations'] ?? 'missing');
        $this->expect('bundle row: shipment_type', $shipsSeparately ? 1 : 0, $bundleOptions['shipment_type'] ?? 'missing');
        $this->expect(
            'bundle row: info_buyRequest names the selections',
            3,
            count($bundleOptions['info_buyRequest']['bundle_option'] ?? []),
        );
        foreach ($this->bundle['components'] as $component) {
            $row = $rows[$component['sku']];
            $this->expect($component['sku'] . ': parent_item_id', $bundleItemId, (int) $row['parent_item_id']);
            $selection = json_decode((string) ($this->options($row)['bundle_selection_attributes'] ?? 'null'), true);
            $this->expect($component['sku'] . ': quantity per bundle', $component['qty_per_bundle'], (float) ($selection['qty'] ?? -1));
            $this->expect($component['sku'] . ': option id is a string', true, is_string($selection['option_id'] ?? null));
            if ($pricedOnChildren) {
                $this->expect($component['sku'] . ': selection price', $component['price'], (float) ($selection['price'] ?? -1));
            }
            $buyRequest = $this->options($row)['info_buyRequest'] ?? [];
            $this->expect($component['sku'] . ': buy request names the selections', 3, count($buyRequest['bundle_option'] ?? []));
            $this->expect($component['sku'] . ': buy request quantity', self::BUNDLES, (float) ($buyRequest['qty'] ?? -1));
        }
        $this->expectOrderHistoryReadsTheBundle($orderId, $bundleItemId);
        $this->expectLinkerLeavesTheSavedOrderAlone($orderId, 'after placement');

        // read back as a new request reads it
        foreach ($this->loadOrder($orderId)->getAllItems() as $item) {
            if ((int) $item->getItemId() === $bundleItemId) {
                $this->expect('bundle item: has children', true, (bool) $item->getHasChildren());
                $this->expect('bundle item: left out of invoice totals', $pricedOnChildren, $item->isDummy());
                $this->expect('bundle item: left out of shipments', $shipsSeparately, $item->isDummy(true));
            } else {
                $this->expect($item->getSku() . ': left out of invoice totals', !$pricedOnChildren, $item->isDummy());
                $this->expect($item->getSku() . ': left out of shipments', !$shipsSeparately, $item->isDummy(true));
            }
        }

        // stock at placement, written by the stock registration package
        foreach ($this->bundle['components'] as $component) {
            $ordered = $component['qty_per_bundle'] * self::BUNDLES;
            if ($this->inventoryInstalled()) {
                $this->expect($component['sku'] . ': reserved at placement', -$ordered, $this->reservationSum($orderId, $component['sku']));
                $this->expect($component['sku'] . ': on the shelf at placement', self::STOCK_BEFORE, $this->physicalQty($component['sku']));
            } else {
                $this->expect($component['sku'] . ': stock at placement', self::STOCK_BEFORE - $ordered, $this->physicalQty($component['sku']));
            }
        }
        if ($this->inventoryInstalled()) {
            $this->expect('bundle sku: reservations', 0, count($this->reservationRows($orderId, self::BUNDLE_SKU)));
        }

        // one of the two bundles invoiced by naming the bundle row, then the other the same way
        $firstInvoice = $this->invoice($orderId, [$bundleItemId => 1.0]);
        $this->expectMoney('invoice of one bundle', 200.0, 42.0, $this->document('sales_invoice', $firstInvoice));
        $rows = $this->rows($orderId);
        if ($pricedOnChildren) {
            foreach ($this->bundle['components'] as $component) {
                $this->expect($component['sku'] . ': invoiced after one bundle', $component['qty_per_bundle'], (float) $rows[$component['sku']]['qty_invoiced']);
            }
        } else {
            $this->expect('bundle row: invoiced after one bundle', 1.0, (float) $rows[self::BUNDLE_SKU]['qty_invoiced']);
        }
        $this->trace($orderId, 'one bundle invoiced');
        $secondInvoice = $this->invoice($orderId, [$bundleItemId => 1.0]);
        $this->trace($orderId, 'the other bundle invoiced');
        $rows = $this->rows($orderId);
        $this->expect('bundle row: invoiced after both', self::BUNDLES, (float) $rows[self::BUNDLE_SKU]['qty_invoiced']);
        foreach ($this->bundle['components'] as $component) {
            $this->expect(
                $component['sku'] . ': invoiced after both',
                $component['qty_per_bundle'] * self::BUNDLES,
                (float) $rows[$component['sku']]['qty_invoiced'],
            );
        }
        $this->expectMoney('invoice of the rest', 200.0, 42.0, $this->document('sales_invoice', $secondInvoice));
        $this->expect('order: total invoiced', 484.0, (float) $this->document('sales_order', $orderId)['total_invoiced']);

        // one bundle shipped: the bundle row when it ships together, the component rows when separately
        $oneBundle = [$bundleItemId => 1.0];
        $itsComponents = [];
        foreach ($this->bundle['components'] as $component) {
            $itsComponents[(int) $rows[$component['sku']]['item_id']] = $component['qty_per_bundle'];
        }
        $this->ship($orderId, $shipsSeparately ? $itsComponents : $oneBundle);
        $this->trace($orderId, 'one bundle shipped');
        foreach ($this->bundle['components'] as $component) {
            $ordered = $component['qty_per_bundle'] * self::BUNDLES;
            if ($this->inventoryInstalled()) {
                $this->expect($component['sku'] . ': on the shelf after one bundle shipped', self::STOCK_BEFORE - $component['qty_per_bundle'], $this->physicalQty($component['sku']));
                $this->expect($component['sku'] . ': still reserved after one bundle shipped', -$component['qty_per_bundle'], $this->reservationSum($orderId, $component['sku']));
            } else {
                $this->expect($component['sku'] . ': stock after one bundle shipped', self::STOCK_BEFORE - $ordered, $this->physicalQty($component['sku']));
            }
        }

        // the other kind of row is refused
        $refusal = $this->refusal(fn () => $this->ship($orderId, $shipsSeparately ? $oneBundle : $itsComponents));
        $this->expect(
            'shipment naming the wrong rows is refused for its shipment type',
            true,
            str_contains($refusal, 'Cannot create shipment as bundle product'),
        );
        $this->expect('shipments after the refused one', 1, $this->documentCount('sales_shipment', $orderId));

        // the rest shipped with no rows named
        $this->ship($orderId);
        $this->trace($orderId, 'the rest shipped');
        $rows = $this->rows($orderId);
        foreach ($this->bundle['components'] as $component) {
            $ordered = $component['qty_per_bundle'] * self::BUNDLES;
            $this->expect($component['sku'] . ': stock after everything shipped', self::STOCK_BEFORE - $ordered, $this->physicalQty($component['sku']));
            if ($this->inventoryInstalled()) {
                $this->expect($component['sku'] . ': reservations after everything shipped', 0.0, $this->reservationSum($orderId, $component['sku']));
            }
            if ($shipsSeparately) {
                $this->expect($component['sku'] . ': shipped', $ordered, (float) $rows[$component['sku']]['qty_shipped']);
            }
        }
        if (!$shipsSeparately) {
            $this->expect('bundle row: shipped', self::BUNDLES, (float) $rows[self::BUNDLE_SKU]['qty_shipped']);
        }
        $this->expect('order state after invoice and shipment', 'complete', $this->document('sales_order', $orderId)['state']);

        // one bundle refunded and returned to stock: the rows that carry the money are named (the
        // components of a dynamic-price bundle, the bundle row of a fixed-price one), then the rest
        // with no rows named
        $firstMemo = $this->refund($orderId, $pricedOnChildren ? $itsComponents : $oneBundle, $componentItemIds);
        $this->trace($orderId, 'one bundle refunded and returned');
        $this->expectMoney('credit memo of one bundle', 200.0, 42.0, $this->document('sales_creditmemo', $firstMemo));
        foreach ($this->bundle['components'] as $component) {
            $ordered = $component['qty_per_bundle'] * self::BUNDLES;
            $this->expect($component['sku'] . ': stock after one bundle returned', self::STOCK_BEFORE - $ordered + $component['qty_per_bundle'], $this->physicalQty($component['sku']));
        }
        $secondMemo = $this->refund($orderId, [], $componentItemIds);
        $this->trace($orderId, 'the rest refunded and returned');
        $this->expectMoney('credit memo of the rest', 200.0, 42.0, $this->document('sales_creditmemo', $secondMemo));
        $order = $this->document('sales_order', $orderId);
        $this->expect('order: total refunded', 484.0, (float) $order['total_refunded']);
        $this->expect('order state after the refunds', 'closed', $order['state']);
        foreach ($this->bundle['components'] as $component) {
            $this->expect($component['sku'] . ': stock after everything returned', self::STOCK_BEFORE, $this->physicalQty($component['sku']));
            if ($this->inventoryInstalled()) {
                $this->expect($component['sku'] . ': reservations after everything returned', 0.0, $this->reservationSum($orderId, $component['sku']));
            }
        }
        $this->expectLinkerLeavesTheSavedOrderAlone($orderId, 'after the refunds');

        self::assertSame([], $this->differences);
    }

    /**
     * The register's own sequence: one invoice for the whole order, no rows named.
     */
    #[DataProvider('bundleKinds')]
    public function testALinkedBundleInvoicedShippedAndRefundedWholeWithNoRowsNamed(
        bool $pricedOnChildren,
        bool $shipsSeparately,
    ): void {
        $orderId = $this->postDescribed($pricedOnChildren, $shipsSeparately);
        $componentItemIds = $this->componentItemIds($orderId);

        $invoice = $this->invoice($orderId);
        $this->trace($orderId, 'everything invoiced');
        $this->expectMoney('invoice of the order', 400.0, 84.0, $this->document('sales_invoice', $invoice));
        $rows = $this->rows($orderId);
        $this->expect('bundle row: invoiced', self::BUNDLES, (float) $rows[self::BUNDLE_SKU]['qty_invoiced']);

        $this->ship($orderId);
        $this->trace($orderId, 'everything shipped');
        foreach ($this->bundle['components'] as $component) {
            $ordered = $component['qty_per_bundle'] * self::BUNDLES;
            $this->expect($component['sku'] . ': invoiced', $ordered, (float) $rows[$component['sku']]['qty_invoiced']);
            $this->expect($component['sku'] . ': stock after shipment', self::STOCK_BEFORE - $ordered, $this->physicalQty($component['sku']));
            if ($this->inventoryInstalled()) {
                $this->expect($component['sku'] . ': reservations after shipment', 0.0, $this->reservationSum($orderId, $component['sku']));
            }
        }
        $this->expect('order state after invoice and shipment', 'complete', $this->document('sales_order', $orderId)['state']);

        $memo = $this->refund($orderId, [], $componentItemIds);
        $this->trace($orderId, 'everything refunded and returned');
        $this->expectMoney('credit memo of the order', 400.0, 84.0, $this->document('sales_creditmemo', $memo));
        $this->expect('order state after the refund', 'closed', $this->document('sales_order', $orderId)['state']);
        foreach ($this->bundle['components'] as $component) {
            $this->expect($component['sku'] . ': stock after the return', self::STOCK_BEFORE, $this->physicalQty($component['sku']));
            if ($this->inventoryInstalled()) {
                $this->expect($component['sku'] . ': reservations after the return', 0.0, $this->reservationSum($orderId, $component['sku']));
            }
        }

        self::assertSame([], $this->differences);
    }

    /**
     * Core's own arithmetic, the same for a checkout order: an invoice with no rows named takes
     * the full ordered quantity for every row that carries no money, whatever was invoiced before.
     * After a partial invoice the next one has to name its rows, as the case above does; otherwise
     * these counters run over, and with Magento Inventory the return of a fixed-price bundle
     * is then booked as a reservation instead of going back on the shelf.
     */
    public function testAfterAPartialInvoiceAnInvoiceWithNoRowsNamedOvercountsTheRowsWithoutMoney(): void
    {
        $orderId = $this->postDescribed(false, false);
        $rows = $this->rows($orderId);
        $bundleItemId = (int) $rows[self::BUNDLE_SKU]['item_id'];
        $this->invoice($orderId, [$bundleItemId => 1.0]);

        $rest = $this->invoice($orderId);

        $this->expectMoney('invoice of the rest', 200.0, 42.0, $this->document('sales_invoice', $rest));
        $rows = $this->rows($orderId);
        $this->expect('bundle row: invoiced', self::BUNDLES, (float) $rows[self::BUNDLE_SKU]['qty_invoiced']);
        $lamp = $this->bundle['components'][0];
        $this->expect('the lamp: invoiced, of 2 ordered', 3.0, (float) $rows[$lamp['sku']]['qty_invoiced']);

        // what it costs: one bundle returned after everything shipped
        $this->ship($orderId);
        $this->refund($orderId, [$bundleItemId => 1.0], $this->componentItemIds($orderId));
        $this->trace($orderId, 'one bundle returned after the over-count');
        foreach ($this->bundle['components'] as $component) {
            $shipped = $component['qty_per_bundle'] * self::BUNDLES;
            if ($this->inventoryInstalled()) {
                $this->expect($component['sku'] . ': not back on the shelf', self::STOCK_BEFORE - $shipped, $this->physicalQty($component['sku']));
                $this->expect($component['sku'] . ': booked as a reservation', $component['qty_per_bundle'], $this->reservationSum($orderId, $component['sku']));
            } else {
                $this->expect($component['sku'] . ': back in stock', self::STOCK_BEFORE - $shipped + $component['qty_per_bundle'], $this->physicalQty($component['sku']));
            }
        }
        self::assertSame([], $this->differences);
    }

    /**
     * Magento Inventory returns a credit memo line to stock only when that line's own row is
     * named; legacy stock also takes the bundle row for its components.
     */
    public function testAReturnToStockThatNamesOnlyTheBundleRow(): void
    {
        $orderId = $this->postDescribed(false, false);
        $bundleItemId = (int) $this->rows($orderId)[self::BUNDLE_SKU]['item_id'];
        $this->invoice($orderId);
        $this->ship($orderId);

        $this->refund($orderId, [$bundleItemId => 1.0], [$bundleItemId]);

        $this->trace($orderId, 'one bundle refunded, the bundle row named for the return');
        foreach ($this->bundle['components'] as $component) {
            $shipped = $component['qty_per_bundle'] * self::BUNDLES;
            $this->expect(
                $component['sku'] . ($this->inventoryInstalled() ? ': not returned' : ': returned'),
                self::STOCK_BEFORE - $shipped + ($this->inventoryInstalled() ? 0.0 : $component['qty_per_bundle']),
                $this->physicalQty($component['sku']),
            );
        }
        self::assertSame([], $this->differences);
    }

    /**
     * A bundle the client does not describe is linked against the catalog as it is now: the types are
     * the product's, the components are matched to the chosen selections by product id.
     */
    public function testAnUndescribedBundleIsLinkedAgainstTheCatalog(): void
    {
        $orderId = $this->post($this->payload(true, true));

        $rows = $this->rows($orderId);
        $bundleItemId = (int) $rows[self::BUNDLE_SKU]['item_id'];
        $options = $this->options($rows[self::BUNDLE_SKU]);
        $this->expect('bundle row: product_calculations, the catalog\'s', $this->bundle['price_type'] === 1 ? 1 : 0, $options['product_calculations'] ?? 'missing');
        $this->expect('bundle row: shipment_type, the catalog\'s', $this->bundle['shipment_type'], $options['shipment_type'] ?? 'missing');
        $this->expect('bundle row: options listed', 3, count($options['bundle_options'] ?? []));
        foreach ($this->bundle['components'] as $component) {
            $this->expect($component['sku'] . ': parent_item_id', $bundleItemId, (int) $rows[$component['sku']]['parent_item_id']);
        }
        $this->expectOrderHistoryReadsTheBundle($orderId, $bundleItemId);
        self::assertSame([], $this->differences);
    }

    public function testTheSameBundleTwiceOnOneOrderLinksEachToItsOwnComponents(): void
    {
        $orderId = $this->postDescribed(true, false, 2);

        $rows = $this->rowList($orderId);
        self::assertCount(8, $rows);
        foreach ([0, 4] as $bundleAt) {
            self::assertSame(self::BUNDLE_SKU, $rows[$bundleAt]['sku']);
            self::assertNull($rows[$bundleAt]['parent_item_id']);
            self::assertCount(3, $this->options($rows[$bundleAt])['bundle_options'] ?? []);
            foreach ([1, 2, 3] as $offset) {
                self::assertSame(
                    (int) $rows[$bundleAt]['item_id'],
                    (int) $rows[$bundleAt + $offset]['parent_item_id'],
                    'row ' . ($bundleAt + $offset) . ' belongs to the bundle before it',
                );
            }
        }
    }

    public function testAComponentNamingABundleThatIsNotOnTheOrderIsRefused(): void
    {
        $payload = $this->payload(true, false, 1, $this->description(true, false));
        array_shift($payload['items']);

        $this->expectRefusedAndNothingStored($payload, 'which is not on the order before it');
    }

    public function testAnUndescribedSelectionTheCatalogDoesNotHoldIsRefused(): void
    {
        $payload = $this->payload(true, false);
        $payload['items'][0]['product_option']['extension_attributes']['bundle_options'][0]['option_selections'] = [99999999];

        $this->expectRefusedAndNothingStored($payload, 'which the catalog does not hold for it');
    }

    public function testADescribedComponentInAnotherQuantityThanTheBundleLineStatesIsRefused(): void
    {
        $payload = $this->payload(true, false, 1, $this->description(true, false));
        $payload['items'][0]['product_option']['extension_attributes']['bundle_options'][0]['option_qty'] = 3;

        $this->expectRefusedAndNothingStored(
            $payload,
            sprintf('sells 1 per bundle, and the bundle "%s" states 3', self::BUNDLE_SKU),
        );
    }

    public function testTheChildOfAConfigurableIsLeftAsItArrived(): void
    {
        $payload = $this->payload(true, false);
        $configurable = $this->line('some-configurable', 'Some configurable', 1, 'configurable', 1.0, 10.0);
        $variant = $this->line('some-variant', 'Some variant', 2, 'simple', 1.0, 0.0);
        $variant['parent_item'] = ['sku' => 'some-configurable', 'product_type' => 'configurable'];
        $payload['items'] = [$configurable, $variant];
        $order = $this->deserialize($payload);
        $namedParent = $order->getItems()[1]->getParentItem();

        self::$objectManager->create(BundleRowLinker::class)->link($order);

        self::assertSame($namedParent, $order->getItems()[1]->getParentItem(), 'the variant keeps the parent it arrived with');
        self::assertNull($order->getItems()[0]->getProductOptions());
    }

    /**
     * A bundle bought on the storefront is saved through the same repository, with no id yet and its
     * components already pointing at the bundle row. The plugin runs on that save and has to leave every
     * row as checkout built it.
     */
    public function testABundleBoughtAtCheckoutIsSavedAsCheckoutBuiltIt(): void
    {
        [$orderId, $built] = $this->checkout();

        $rows = $this->rowList($orderId);
        self::assertCount(4, $rows, 'checkout saves the bundle and its three components');
        self::assertSame('bundle', $rows[0]['product_type']);
        self::assertNull($rows[0]['parent_item_id']);
        self::assertCount(3, $this->options($rows[0])['bundle_options'] ?? [], 'checkout wrote the bundle\'s options');
        foreach ([1, 2, 3] as $at) {
            self::assertSame((int) $rows[0]['item_id'], (int) $rows[$at]['parent_item_id'], $rows[$at]['sku'] . ' belongs to the bundle');
        }
        self::assertEquals(
            $built,
            array_map(fn (array $row): array => $this->options($row), $rows),
            'every row is stored with the options checkout built, the plugin changed none',
        );
    }

    /**
     * A save that failed and is tried again hands the plugin an order it has already linked.
     */
    public function testTheLinkerCalledTwiceBeforeTheSaveChangesNothingTheSecondTime(): void
    {
        $order = $this->deserialize($this->payload(true, false, 1, $this->description(true, false)));
        $linker = self::$objectManager->create(BundleRowLinker::class);
        $linker->link($order);
        $bundle = $order->getItems()[0];
        $afterOnce = array_map(static fn ($item) => $item->getProductOptions(), $order->getItems());

        $linker->link($order);

        self::assertSame($afterOnce, array_map(static fn ($item) => $item->getProductOptions(), $order->getItems()));
        foreach ([1, 2, 3] as $at) {
            self::assertSame($bundle, $order->getItems()[$at]->getParentItem());
        }
    }

    /**
     * A client reads a stored order with GET /V1/orders/:id and posts the body back, as an integration does
     * to change a status. The bundle was sold shipped the other way than the catalog ships it, so a bundle
     * rebuilt from the catalog would show in the stored options.
     */
    public function testAnOrderReadOverTheApiAndPostedBackKeepsTheOptionsItWasStoredWith(): void
    {
        $shipsSeparately = $this->bundle['shipment_type'] !== AbstractType::SHIPMENT_SEPARATELY;
        $orderId = $this->postDescribed(true, $shipsSeparately);
        $stored = array_column($this->rowList($orderId), 'product_options', 'item_id');
        $read = self::$objectManager->get(ServiceOutputProcessor::class)
            ->process($this->loadOrder($orderId), OrderRepositoryInterface::class, 'get');
        $bundleRow = array_values(array_filter($read['items'], static fn (array $item): bool => $item['product_type'] === 'bundle'))[0];
        $this->expect('read: price type', 'dynamic', $bundleRow['extension_attributes']['bundle_price_type'] ?? null);
        $this->expect(
            'read: shipment type',
            $shipsSeparately ? 'separately' : 'together',
            $bundleRow['extension_attributes']['bundle_shipment_type'] ?? null,
        );

        $this->expect('posted back: refused with', '', $this->refusal(fn () => $this->post($read)));

        $this->expect('posted back: product options', $stored, array_column($this->rowList($orderId), 'product_options', 'item_id'));
        self::assertSame([], $this->differences);
    }

    public function testABundleLineThatNoComponentNamesIsLeftAsItArrived(): void
    {
        $payload = $this->payload(true, false);
        $payload['items'] = [$payload['items'][0]];
        $order = $this->deserialize($payload);

        self::$objectManager->create(BundleRowLinker::class)->link($order);

        self::assertNull($order->getItems()[0]->getProductOptions());
    }

    public function testOneComponentOfADynamicPriceBundleIsRefundedAlone(): void
    {
        $orderId = $this->postDescribed(true, false);
        $rows = $this->rows($orderId);
        $this->invoice($orderId);
        $this->ship($orderId);
        $lamp = $this->bundle['components'][0];

        $memo = $this->refund($orderId, [(int) $rows[$lamp['sku']]['item_id'] => 1.0], []);

        $this->expectMoney('credit memo of one lamp', 100.0, 21.0, $this->document('sales_creditmemo', $memo));
        $rows = $this->rows($orderId);
        $this->expect('the lamp: refunded', 1.0, (float) $rows[$lamp['sku']]['qty_refunded']);
        $this->expect('the next component: refunded', 0.0, (float) $rows[$this->bundle['components'][1]['sku']]['qty_refunded']);
        self::assertSame([], $this->differences);
    }

    public function testADynamicPriceBundleCannotBeRefundedByNamingTheBundleRow(): void
    {
        $orderId = $this->postDescribed(true, false);
        $rows = $this->rows($orderId);
        $this->invoice($orderId);
        $this->ship($orderId);

        $refusal = $this->refusal(fn () => $this->refund($orderId, [(int) $rows[self::BUNDLE_SKU]['item_id'] => 1.0], []));

        self::assertStringContainsString('The creditmemo contains incorrect product items', $refusal);
        self::assertSame(0, $this->documentCount('sales_creditmemo', $orderId));
    }

    public function testOneComponentOfAFixedPriceBundleCannotBeRefundedAlone(): void
    {
        $orderId = $this->postDescribed(false, false);
        $rows = $this->rows($orderId);
        $this->invoice($orderId);
        $this->ship($orderId);
        $lamp = $this->bundle['components'][0];

        $refusal = $this->refusal(fn () => $this->refund($orderId, [(int) $rows[$lamp['sku']]['item_id'] => 1.0], []));

        self::assertStringContainsString('The creditmemo contains incorrect product items', $refusal);
        self::assertSame(0, $this->documentCount('sales_creditmemo', $orderId));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function expectRefusedAndNothingStored(array $payload, string $message): void
    {
        $before = $this->ordersPlaced();

        $refusal = $this->refusal(fn () => $this->post($payload));

        self::assertStringContainsString($message, $refusal);
        self::assertSame($before, $this->ordersPlaced(), 'the refused order is not stored');
    }
}
