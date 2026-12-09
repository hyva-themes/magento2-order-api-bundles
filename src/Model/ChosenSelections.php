<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Item;

/**
 * What a bundle row chose, from `product_option.extension_attributes.bundle_options`:
 * the selections per option, and the quantity per bundle the row states for an
 * option with a single selection.
 */
class ChosenSelections
{
    /**
     * @param array<int, int[]> $selectionsByOption selection ids by option id
     * @param array<int, float> $statedQtyByOption quantity per bundle by option id, only for an option
     *     with one selection whose `option_qty` is above 0
     */
    private function __construct(
        private readonly array $selectionsByOption,
        private readonly array $statedQtyByOption,
    ) {
    }

    /**
     * @throws LocalizedException when the row names no selections
     */
    public static function of(Item $bundle): self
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
            throw new LocalizedException(__('The bundle "%1" names no selections.', $bundle->getSku()));
        }
        return new self($selectionsByOption, $statedQtyByOption);
    }

    /**
     * @return int[]
     */
    public function optionIds(): array
    {
        return array_keys($this->selectionsByOption);
    }

    /**
     * @return int[] every selection id, across the options
     */
    public function selectionIds(): array
    {
        return array_merge(...array_values($this->selectionsByOption));
    }

    public function hasOption(int $optionId): bool
    {
        return isset($this->selectionsByOption[$optionId]);
    }

    public function holds(int $optionId, int $selectionId): bool
    {
        return in_array($selectionId, $this->selectionsByOption[$optionId] ?? [], true);
    }

    public function statedQtyPerBundle(int $optionId): ?float
    {
        return $this->statedQtyByOption[$optionId] ?? null;
    }

    /**
     * The buy request a checkout order keeps on every component: the storefront's order history reads it.
     *
     * @return array<string, mixed>
     */
    public function buyRequest(float $bundles): array
    {
        $buyRequest = ['qty' => $bundles, 'bundle_option' => [], 'bundle_option_qty' => []];
        foreach ($this->selectionsByOption as $optionId => $selectionIds) {
            $buyRequest['bundle_option'][$optionId] = $selectionIds;
            if (isset($this->statedQtyByOption[$optionId])) {
                $buyRequest['bundle_option_qty'][$optionId] = $this->statedQtyByOption[$optionId];
            }
        }
        return $buyRequest;
    }
}
