<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Hyva\OrderApiBundles\Exception\BundleRefusedException;
use Magento\Bundle\Model\Product\Type as BundleType;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order\Item;

/**
 * Places the components of an undescribed bundle against the catalog as it is
 * now: the order says nothing else. Components are matched to the selections
 * the bundle row chose by product id, and the bundle's two types are the
 * product's. The choice has to be one the checkout takes: every required
 * option chosen, one selection under an option that takes one, and the
 * catalog's quantity for a selection whose quantity cannot be changed. The catalog is read in the order's store view, as the checkout
 * reads it: the option titles, the selection names and the selection prices
 * are that store view's.
 */
class CatalogComponents
{
    /**
     * The option types under which the checkout takes one selection.
     */
    private const ONE_SELECTION_TYPES = ['select', 'radio'];

    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly Quantities $quantities,
        private readonly StorefrontEnvironment $storefront,
    ) {
    }

    /**
     * @param Item[] $components
     * @param int $storeId the order's store view; 0 reads the catalog in the store of the call
     * @throws BundleRefusedException when the catalog's bundle cannot place a component or a chosen selection
     */
    public function place(Item $bundle, array $components, ChosenSelections $chosen, float $baseToOrderRate, int $storeId): CatalogMatch
    {
        return $this->storefront->run(
            $storeId,
            fn (): CatalogMatch => $this->placeInStore($bundle, $components, $chosen, $baseToOrderRate, $storeId),
        );
    }

    /**
     * @param Item[] $components
     * @throws BundleRefusedException
     */
    private function placeInStore(Item $bundle, array $components, ChosenSelections $chosen, float $baseToOrderRate, int $storeId): CatalogMatch
    {
        $product = $this->bundleProduct($bundle, $storeId);
        /** @var BundleType $type */
        $type = $product->getTypeInstance();
        $priceType = BundlePriceType::ofProduct($product->getPriceType());
        $options = $type->getOptionsCollection($product);
        $selections = $type->getSelectionsByIds($chosen->selectionIds(), $product)->getItems();
        $this->refuseUnknownSelections($bundle, $chosen->selectionIds(), $selections);
        $this->refuseChoicesTheOptionsDoNotAllow($bundle, $chosen, $options->getItems());

        $linked = [];
        $unmatched = $components;
        foreach ($selections as $selection) {
            $optionId = (int) $selection->getOptionId();
            if (!$chosen->holds($optionId, (int) $selection->getSelectionId())) {
                throw new BundleRefusedException(RefusalReason::CatalogSelectionUnderOtherOption, __(
                    'The bundle "%1" names the selection "%2" under an option it does not belong to.',
                    $bundle->getSku(),
                    $selection->getSku(),
                ));
            }
            $component = $this->takeComponent(
                $bundle,
                $unmatched,
                (int) $selection->getEntityId(),
                $chosen->statedQtyPerBundle($optionId),
            );
            if ($component === null) {
                throw new BundleRefusedException(RefusalReason::CatalogSelectionNotSold, __(
                    'The bundle "%1" names the selection "%2", and no line of it sells that product in that quantity.',
                    $bundle->getSku(),
                    $selection->getSku(),
                ));
            }
            $qtyPerBundle = $this->quantities->perBundle($bundle, $component);
            $this->refuseOtherQtyThanTheCatalogFixes($bundle, $component, $selection, $qtyPerBundle);
            $option = $options->getItemById($optionId);
            // A dynamic bundle's rows carry the money, in the order's currency as posted. A fixed bundle's
            // selection prices come from the catalog, in the base currency; the bundle row lists them in the
            // order's currency, as the checkout does.
            $unitPrice = $priceType === BundlePriceType::Dynamic
                ? (float) $component->getPrice()
                : (float) $product->getPriceModel()->getSelectionFinalTotalPrice($product, $selection, 0, 1);
            $linked[] = new LinkedComponent(
                item: $component,
                optionId: $optionId,
                optionTitle: (string) ($option?->getTitle() ?: $option?->getDefaultTitle()),
                selectionId: (int) $selection->getSelectionId(),
                selectionTitle: (string) $selection->getName(),
                unitPrice: $unitPrice,
                listedUnitPrice: $priceType === BundlePriceType::Dynamic ? $unitPrice : $unitPrice * $baseToOrderRate,
                qtyPerBundle: $qtyPerBundle,
            );
        }
        if ($unmatched !== []) {
            throw new BundleRefusedException(RefusalReason::LineNotACatalogSelection, __(
                'The line "%1" is not one of the selections the bundle "%2" names.',
                reset($unmatched)->getSku(),
                $bundle->getSku(),
            ));
        }
        return new CatalogMatch($linked, $priceType, BundleShipmentType::ofProduct($product->getShipmentType()));
    }

    /**
     * @throws BundleRefusedException when the catalog holds no bundle under the row's product id
     */
    private function bundleProduct(Item $bundle, int $storeId): Product
    {
        try {
            $product = $this->productRepository->getById((int) $bundle->getProductId(), false, $storeId);
        } catch (NoSuchEntityException) {
            $product = null;
        }
        if (!$product instanceof Product || !$product->getTypeInstance() instanceof BundleType) {
            throw new BundleRefusedException(RefusalReason::CatalogBundleNotFound, __(
                'The line "%1" names no bundle the catalog holds. Describe the bundle to place it without the catalog.',
                $bundle->getSku(),
            ));
        }
        return $product;
    }

    /**
     * @param int[] $selectionIds the selections the bundle row names
     * @param Product[] $selections the ones the catalog holds for this bundle
     * @throws BundleRefusedException
     */
    private function refuseUnknownSelections(Item $bundle, array $selectionIds, array $selections): void
    {
        $known = array_map(static fn (Product $selection): int => (int) $selection->getSelectionId(), $selections);
        $unknown = array_values(array_diff($selectionIds, $known));
        if ($unknown === []) {
            return;
        }
        $phrase = count($unknown) === 1
            ? __('The bundle "%1" names the selection %2, which the catalog does not hold for it.', $bundle->getSku(), $unknown[0])
            : __('The bundle "%1" names the selections %2, which the catalog does not hold for it.', $bundle->getSku(), implode(', ', $unknown));
        throw new BundleRefusedException(RefusalReason::CatalogSelectionNotFound, $phrase);
    }

    /**
     * Refuses a choice the checkout would not take: a required option the bundle row chooses nothing under, or
     * several selections under an option that takes one (a drop-down or radio buttons).
     *
     * @param DataObject[] $options every option of the bundle
     * @throws BundleRefusedException
     */
    private function refuseChoicesTheOptionsDoNotAllow(Item $bundle, ChosenSelections $chosen, array $options): void
    {
        $missing = [];
        foreach ($options as $option) {
            $optionId = (int) $option->getOptionId();
            $chosenThere = count($chosen->selectionIdsOf($optionId));
            if ($chosenThere > 1 && in_array($option->getType(), self::ONE_SELECTION_TYPES, true)) {
                throw new BundleRefusedException(RefusalReason::OptionTakesOneSelection, __(
                    'The bundle "%1" chooses %2 selections under option %3, which takes one.',
                    $bundle->getSku(),
                    $chosenThere,
                    $optionId,
                ));
            }
            if ($chosenThere === 0 && (bool) $option->getRequired()) {
                $missing[] = $optionId;
            }
        }
        if ($missing === []) {
            return;
        }
        $phrase = count($missing) === 1
            ? __('The bundle "%1" chooses nothing under the required option %2.', $bundle->getSku(), $missing[0])
            : __('The bundle "%1" chooses nothing under the required options %2.', $bundle->getSku(), implode(', ', $missing));
        throw new BundleRefusedException(RefusalReason::RequiredOptionNotChosen, $phrase);
    }

    /**
     * Refuses a line whose quantity per bundle is not the one the catalog fixes for its selection: a selection
     * whose quantity the customer cannot change is sold in its own quantity at checkout, 1 where it has none.
     *
     * @throws BundleRefusedException
     */
    private function refuseOtherQtyThanTheCatalogFixes(Item $bundle, Item $component, Product $selection, float $qtyPerBundle): void
    {
        if ((bool) $selection->getSelectionCanChangeQty()) {
            return;
        }
        $fixed = (float) $selection->getSelectionQty() ?: 1.0;
        if ($this->quantities->same($qtyPerBundle, $fixed)) {
            return;
        }
        throw new BundleRefusedException(RefusalReason::QtyFixedByCatalog, __(
            'The line "%1" sells %2 per bundle of "%3", and the catalog fixes the quantity of that selection at %4.',
            $component->getSku(),
            $qtyPerBundle,
            $bundle->getSku(),
            $fixed,
        ));
    }

    /**
     * The first line not yet matched that sells the product, taken off the list. Where the bundle row
     * states the quantity per bundle, the line has to sell that quantity for every bundle ordered.
     *
     * @param Item[] $unmatched
     */
    private function takeComponent(Item $bundle, array &$unmatched, int $productId, ?float $statedQty): ?Item
    {
        foreach ($unmatched as $index => $component) {
            if ((int) $component->getProductId() !== $productId) {
                continue;
            }
            if ($statedQty !== null && !$this->quantities->same($this->quantities->perBundle($bundle, $component), $statedQty)) {
                continue;
            }
            unset($unmatched[$index]);
            return $component;
        }
        return null;
    }
}
