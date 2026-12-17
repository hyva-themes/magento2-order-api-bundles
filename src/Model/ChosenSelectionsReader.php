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
 *
 * Each option is sent once and each selection once, under one option. Magento's own conversion of
 * `bundle_options` to the bundle row's buy request adds repeated entries up, so a repeat is refused before the
 * choice is read, rather than stored one way on the bundle row and another on its components. A bundle row that
 * chooses no selection is refused.
 */
class ChosenSelectionsReader
{
    /**
     * @throws BundleRefusedException when the row names an option or a selection twice, or chooses nothing
     */
    public function read(Item $bundle): ChosenSelections
    {
        $selectionsByOption = [];
        $statedQtyByOption = [];
        $optionsSent = [];
        $selectionsSent = [];
        $chosenOptions = $bundle->getProductOption()?->getExtensionAttributes()?->getBundleOptions() ?? [];
        foreach ($chosenOptions as $chosenOption) {
            $optionId = (int) $chosenOption->getOptionId();
            if (isset($optionsSent[$optionId])) {
                throw new BundleRefusedException(RefusalReason::OptionChosenTwice, __(
                    'The bundle "%1" sends option %2 twice in bundle_options. Send each option once.',
                    $bundle->getSku(),
                    $optionId,
                ));
            }
            $optionsSent[$optionId] = true;
            $selectionIds = array_map('intval', $chosenOption->getOptionSelections() ?? []);
            foreach ($selectionIds as $selectionId) {
                if (isset($selectionsSent[$selectionId])) {
                    throw new BundleRefusedException(RefusalReason::SelectionChosenTwice, __(
                        'The bundle "%1" chooses selection %2 twice in bundle_options. Send each selection once,'
                        . ' under its own option.',
                        $bundle->getSku(),
                        $selectionId,
                    ));
                }
                $selectionsSent[$selectionId] = true;
            }
            if ($selectionIds === []) {
                continue;
            }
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
