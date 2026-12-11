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
        $buyRequest = $chosen->buyRequest((float) $bundle->getQtyOrdered());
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
}
