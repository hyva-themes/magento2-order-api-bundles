<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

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
    public function __construct(
        private readonly array $selectionsByOption,
        private readonly array $statedQtyByOption,
    ) {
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

    public function holds(int $optionId, int $selectionId): bool
    {
        return in_array($selectionId, $this->selectionsByOption[$optionId] ?? [], true);
    }

    public function statedQtyPerBundle(int $optionId): ?float
    {
        return $this->statedQtyByOption[$optionId] ?? null;
    }

    /**
     * @return int[] the selection ids chosen under the option; none where it chose nothing there
     */
    public function selectionIdsOf(int $optionId): array
    {
        return $this->selectionsByOption[$optionId] ?? [];
    }

    /**
     * Whether the row chose exactly one selection under the option.
     */
    public function hasOneSelection(int $optionId): bool
    {
        return count($this->selectionsByOption[$optionId] ?? []) === 1;
    }

    /**
     * The buy request a checkout order keeps on every component: the storefront's order history and a reorder
     * read it.
     *
     * @param array<int, float> $qtyPerBundleByOption the quantity per bundle of each option with one selection,
     *     as the components sell it; an option left out keeps the quantity the row states, if any
     * @return array<string, mixed>
     */
    public function buyRequest(float $bundles, array $qtyPerBundleByOption = []): array
    {
        $buyRequest = ['qty' => $bundles, 'bundle_option' => [], 'bundle_option_qty' => []];
        foreach ($this->selectionsByOption as $optionId => $selectionIds) {
            $buyRequest['bundle_option'][$optionId] = $selectionIds;
            $qty = $qtyPerBundleByOption[$optionId] ?? $this->statedQtyByOption[$optionId] ?? null;
            if ($qty !== null) {
                $buyRequest['bundle_option_qty'][$optionId] = $qty;
            }
        }
        return $buyRequest;
    }
}
