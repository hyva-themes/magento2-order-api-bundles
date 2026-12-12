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
 * Places the components of a described bundle from the description alone. The
 * catalog is not read: a sale is linked as it was made, whatever the bundle
 * looks like by the time the order arrives.
 */
class DescribedComponents
{
    public function __construct(
        private readonly Quantities $quantities,
    ) {
    }

    /**
     * @param Item[] $components
     * @return LinkedComponent[]
     * @throws BundleRefusedException when the components and the bundle row's choices do not fit one another
     */
    public function place(Item $bundle, array $components, BundleDescription $description, ChosenSelections $chosen): array
    {
        $linked = [];
        $claimed = [];
        foreach ($components as $component) {
            $said = $description->of($component);
            if (!$chosen->holds($said->optionId, $said->selectionId)) {
                throw new BundleRefusedException(RefusalReason::SelectionNotChosen, __(
                    'The line "%1" names selection %2 under option %3, which the bundle "%4" does not choose.',
                    $component->getSku(),
                    $said->selectionId,
                    $said->optionId,
                    $bundle->getSku(),
                ));
            }
            if (isset($claimed[$said->selectionId])) {
                throw new BundleRefusedException(RefusalReason::SelectionNamedTwice, __(
                    'Two lines of the bundle "%1" name selection %2.',
                    $bundle->getSku(),
                    $said->selectionId,
                ));
            }
            $claimed[$said->selectionId] = true;
            $qtyPerBundle = $this->quantities->perBundle($bundle, $component);
            $this->refuseOtherQuantity($bundle, $component, $chosen->statedQtyPerBundle($said->optionId), $qtyPerBundle);
            $linked[] = new LinkedComponent(
                $component,
                $said->optionId,
                $said->optionTitle,
                $said->selectionId,
                (string) $component->getName(),
                $said->selectionPrice,
                $said->selectionPrice,
                $qtyPerBundle,
            );
        }
        $unsold = array_diff($chosen->selectionIds(), array_keys($claimed));
        if ($unsold !== []) {
            throw new BundleRefusedException(RefusalReason::ChosenSelectionNotSold, __(
                'The bundle "%1" chooses selection %2, and no line of it sells it.',
                $bundle->getSku(),
                implode(', ', $unsold),
            ));
        }
        return $linked;
    }

    /**
     * @throws BundleRefusedException when the bundle row states a quantity per bundle the line does not sell
     */
    private function refuseOtherQuantity(Item $bundle, Item $component, ?float $stated, float $qtyPerBundle): void
    {
        if ($stated === null || $this->quantities->same($stated, $qtyPerBundle)) {
            return;
        }
        throw new BundleRefusedException(RefusalReason::QtyDiffersFromOptionQty, __(
            'The line "%1" sells %2 per bundle, and the bundle "%3" states %4.',
            $component->getSku(),
            $qtyPerBundle,
            $bundle->getSku(),
            $stated,
        ));
    }
}
