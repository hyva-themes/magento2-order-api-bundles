<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Hyva\OrderApiBundles\Exception\BundleRefusedException;
use Magento\Sales\Model\Order\Item;

/**
 * Reads what a bundle row chose off its `product_option.extension_attributes.bundle_options`.
 * A bundle row that chooses no selection is refused.
 */
class ChosenSelectionsReader
{
    public function read(Item $bundle): ChosenSelections
    {
        $selectionsByOption = [];
        $statedQtyByOption = [];
        $chosenOptions = $bundle->getProductOption()?->getExtensionAttributes()?->getBundleOptions() ?? [];
        foreach ($chosenOptions as $chosenOption) {
            $selectionIds = array_values(array_unique(array_map('intval', $chosenOption->getOptionSelections() ?? [])));
            if ($selectionIds === []) {
                continue;
            }
            $optionId = (int) $chosenOption->getOptionId();
            $selectionsByOption[$optionId] = $selectionIds;
            $statedQty = (float) $chosenOption->getOptionQty();
            if (count($selectionIds) === 1 && $statedQty > 0) {
                $statedQtyByOption[$optionId] = $statedQty;
            }
        }
        if ($selectionsByOption === []) {
            throw new BundleRefusedException(RefusalReason::NoSelections, __('The bundle "%1" names no selections.', $bundle->getSku()));
        }
        return new ChosenSelections($selectionsByOption, $statedQtyByOption);
    }
}
