<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\Order\Item;

/**
 * Writes the product options a checkout order has on a bundle and its
 * components, and points each component at its bundle so the save writes
 * `parent_item_id`. Invoices, shipments, credit memos, cancellations and the
 * stock code read these options, never the catalog. Ids are strings, as a
 * checkout order has them: the storefront's order history requires it.
 *
 * The buy request, on the bundle row and on each component, names the
 * quantity per bundle of every option with one selection, as the components
 * sell it, so a reorder and an order read and posted as a new one take that
 * quantity. The bundle row's buy request is built by core from its posted
 * `bundle_options`, so the quantity is set on those too. An option with
 * several selections names no quantity, as at checkout.
 */
class CheckoutOptions
{
    public function __construct(
        private readonly Json $json,
    ) {
    }

    /**
     * @param LinkedComponent[] $components
     */
    public function write(
        Item $bundle,
        array $components,
        BundlePriceType $priceType,
        BundleShipmentType $shipmentType,
        ChosenSelections $chosen,
    ): void {
        $qtyPerBundleByOption = $this->qtyPerBundleByOption($components, $chosen);
        $buyRequest = $chosen->buyRequest((float) $bundle->getQtyOrdered(), $qtyPerBundleByOption);
        $this->stateOptionQuantities($bundle, $qtyPerBundleByOption);
        $displayOptions = [];
        foreach ($components as $linked) {
            $optionId = (string) $linked->optionId;
            $displayOptions[$optionId] ??= ['option_id' => $optionId, 'label' => $linked->optionTitle, 'value' => []];
            $displayOptions[$optionId]['value'][] = [
                'title' => $linked->selectionTitle,
                'qty' => $linked->qtyPerBundle,
                'price' => $linked->listedUnitPrice * $linked->qtyPerBundle,
            ];
            $componentOptions = $linked->item->getProductOptions() ?: [];
            $componentOptions['info_buyRequest'] = $buyRequest;
            $componentOptions['bundle_selection_attributes'] = $this->json->serialize([
                'price' => $linked->unitPrice,
                'qty' => $linked->qtyPerBundle,
                'option_label' => $linked->optionTitle,
                'option_id' => $optionId,
            ]);
            $linked->item->setProductOptions($componentOptions);
            $linked->item->setParentItem($bundle);
        }
        $bundleOptions = $bundle->getProductOptions() ?: [];
        $bundleOptions['bundle_options'] = $displayOptions;
        $bundleOptions['product_calculations'] = $priceType->productCalculations();
        $bundleOptions['shipment_type'] = $shipmentType->shipmentType();
        $bundle->setProductOptions($bundleOptions);
    }

    /**
     * @param LinkedComponent[] $components
     * @return array<int, float> the quantity per bundle by option id, for each option with one selection
     */
    private function qtyPerBundleByOption(array $components, ChosenSelections $chosen): array
    {
        $quantities = [];
        foreach ($components as $linked) {
            if ($chosen->hasOneSelection($linked->optionId)) {
                $quantities[$linked->optionId] = $linked->qtyPerBundle;
            }
        }
        return $quantities;
    }

    /**
     * Sets the quantity per bundle as the `option_qty` of each posted option with one selection, which core
     * turns into the bundle row's buy request when it saves the row.
     *
     * @param array<int, float> $qtyPerBundleByOption
     */
    private function stateOptionQuantities(Item $bundle, array $qtyPerBundleByOption): void
    {
        $postedOptions = $bundle->getProductOption()?->getExtensionAttributes()?->getBundleOptions() ?? [];
        foreach ($postedOptions as $postedOption) {
            $qty = $qtyPerBundleByOption[(int) $postedOption->getOptionId()] ?? null;
            if ($qty !== null && method_exists($postedOption, 'setOptionQty')) {
                $postedOption->setOptionQty($qty);
            }
        }
    }
}
