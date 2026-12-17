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
            $described = $description->of($component);
            if (!$chosen->holds($described->optionId, $described->selectionId)) {
                throw new BundleRefusedException(RefusalReason::SelectionNotChosen, __(
                    'The line "%1" names selection %2 under option %3, which the bundle "%4" does not choose.',
                    $component->getSku(),
                    $described->selectionId,
                    $described->optionId,
                    $bundle->getSku(),
                ));
            }
            if (isset($claimed[$described->selectionId])) {
                throw new BundleRefusedException(RefusalReason::SelectionNamedTwice, __(
                    'Two lines of the bundle "%1" name selection %2.',
                    $bundle->getSku(),
                    $described->selectionId,
                ));
            }
            $claimed[$described->selectionId] = true;
            $qtyPerBundle = $this->quantities->perBundle($bundle, $component);
            $this->refuseOtherQuantity($bundle, $component, $chosen->statedQtyPerBundle($described->optionId), $qtyPerBundle);
            $linked[] = new LinkedComponent(
                item: $component,
                optionId: $described->optionId,
                optionTitle: $described->optionTitle,
                selectionId: $described->selectionId,
                selectionTitle: (string) $component->getName(),
                unitPrice: $described->selectionPrice,
                listedUnitPrice: $described->selectionPrice,
                qtyPerBundle: $qtyPerBundle,
            );
        }
        $unsold = array_values(array_diff($chosen->selectionIds(), array_keys($claimed)));
        if ($unsold !== []) {
            $phrase = count($unsold) === 1
                ? __('The bundle "%1" chooses selection %2, and no line of it sells it.', $bundle->getSku(), $unsold[0])
                : __('The bundle "%1" chooses the selections %2, and no line of it sells them.', $bundle->getSku(), implode(', ', $unsold));
            throw new BundleRefusedException(RefusalReason::ChosenSelectionNotSold, $phrase);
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
