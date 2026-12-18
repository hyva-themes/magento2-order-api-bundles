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
        foreach ($this->optionsSent($bundle) as $optionId => [$selectionIds, $statedQty]) {
            $selectionsByOption[$optionId] = $selectionIds;
            if (count($selectionIds) === 1 && $statedQty > 0) {
                $statedQtyByOption[$optionId] = $statedQty;
            }
        }
        if ($selectionsByOption === []) {
            throw new BundleRefusedException(RefusalReason::NoSelections, __('The bundle "%1" names no selections.', $bundle->getSku()));
        }
        return new ChosenSelections($selectionsByOption, $statedQtyByOption);
    }

    /**
     * What a stored bundle row posted back chooses, in the shape StoredRows reads the stored choice in.
     *
     * @return array{chosen: array<int, int[]>, chosen_qty: array<int, int>} the selection ids by option id,
     *     sorted, and the `option_qty` of each option that sends one above 0; both empty where the row chooses
     *     nothing
     * @throws BundleRefusedException when the row names an option or a selection twice
     */
    public function readPostedBack(Item $bundle): array
    {
        $chosen = [];
        $chosenQty = [];
        foreach ($this->optionsSent($bundle) as $optionId => [$selectionIds, $statedQty]) {
            // An empty value names no selection, as the stored buy request reads it
            $selectionIds = array_values(array_filter($selectionIds, static fn (int $selectionId): bool => $selectionId > 0));
            if ($selectionIds === []) {
                continue;
            }
            sort($selectionIds);
            $chosen[$optionId] = $selectionIds;
            if ($statedQty > 0) {
                $chosenQty[$optionId] = (int) $statedQty;
            }
        }
        ksort($chosen);
        return ['chosen' => $chosen, 'chosen_qty' => $chosenQty];
    }

    /**
     * @return array<int, array{0: int[], 1: float}> the selection ids and the stated `option_qty` by option id,
     *     in the order sent; an option without selections is left out
     * @throws BundleRefusedException when the row names an option or a selection twice
     */
    private function optionsSent(Item $bundle): array
    {
        $options = [];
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
            $sent = array_map('intval', $chosenOption->getOptionSelections() ?? []);
            foreach ($sent as $selectionId) {
                // An empty value names no selection, so it is never one sent twice
                if ($selectionId > 0 && isset($selectionsSent[$selectionId])) {
                    throw new BundleRefusedException(RefusalReason::SelectionChosenTwice, __(
                        'The bundle "%1" chooses selection %2 twice in bundle_options. Send each selection once,'
                        . ' under its own option.',
                        $bundle->getSku(),
                        $selectionId,
                    ));
                }
                $selectionsSent[$selectionId] = true;
            }
            $selectionIds = array_values(array_unique($sent));
            if ($selectionIds !== []) {
                $options[$optionId] = [$selectionIds, (float) $chosenOption->getOptionQty()];
            }
        }
        return $options;
    }
}
