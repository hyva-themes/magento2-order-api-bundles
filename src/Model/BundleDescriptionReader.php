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
 * Reads a bundle's description off the extension attributes of its row and
 * its components. A bundle is described in full, or not at all: a gap is
 * refused, never filled from the catalog.
 */
class BundleDescriptionReader
{
    /**
     * @param Item[] $components the rows that name this bundle
     * @return BundleDescription|null null when no component of the bundle carries any part of a description
     * @throws BundleRefusedException when the description is incomplete or holds a value that cannot be one
     */
    public function read(Item $bundle, array $components): ?BundleDescription
    {
        $bundleValues = $this->values($bundle, $this->attributes(onBundleRow: true));
        $componentValues = [];
        foreach ($components as $component) {
            $componentValues[spl_object_id($component)] = $this->values($component, $this->attributes(onBundleRow: false));
        }
        // The order read returns the two bundle-row types and nothing on the components, so a read order
        // posted as a new one carries just those; with no component stating anything, it is undescribed.
        // A type the row states still has to be one; refuseOtherTypes() holds it to the catalog's.
        if (!$this->statesAnything(array_values($componentValues))) {
            $this->refuseValuesThatAreNoType($bundle, $bundleValues);
            return null;
        }
        $missing = $this->missing($bundle, $bundleValues, $components, $componentValues);
        if ($missing !== []) {
            throw new BundleRefusedException(RefusalReason::DescriptionIncomplete, __(
                'The bundle "%1" is described in part. Send the whole description or none of it. Missing: %2.',
                $bundle->getSku(),
                implode('; ', $missing),
            ));
        }

        $descriptions = [];
        foreach ($components as $component) {
            $values = $componentValues[spl_object_id($component)];
            $descriptions[spl_object_id($component)] = $this->component($bundle, $component, $values);
        }
        return new BundleDescription(
            $this->priceType($bundle, (string) $bundleValues[DescriptionAttribute::PriceType->value]),
            $this->shipmentType($bundle, (string) $bundleValues[DescriptionAttribute::ShipmentType->value]),
            $descriptions,
        );
    }

    /**
     * Holds an undescribed bundle's row to the types the catalog gives the bundle: a type the row states
     * decides which rows carry the money or ship, so one the catalog disagrees with is refused, not replaced.
     *
     * @throws BundleRefusedException when the row states a value that is no type, or a type other than the catalog's
     */
    public function refuseOtherTypes(Item $bundle, BundlePriceType $catalogPriceType, BundleShipmentType $catalogShipmentType): void
    {
        [$priceType, $shipmentType] = $this->statedTypes($bundle, $this->values($bundle, $this->attributes(onBundleRow: true)));
        if ($priceType !== null && $priceType !== $catalogPriceType) {
            throw new BundleRefusedException(RefusalReason::PriceTypeDiffersFromCatalog, __(
                'The bundle "%1" states the price type "%2", and the catalog has "%3" for it. Send the whole description to link it as sold, or leave the types out.',
                $bundle->getSku(),
                $priceType->value,
                $catalogPriceType->value,
            ));
        }
        if ($shipmentType !== null && $shipmentType !== $catalogShipmentType) {
            throw new BundleRefusedException(RefusalReason::ShipmentTypeDiffersFromCatalog, __(
                'The bundle "%1" states the shipment type "%2", and the catalog has "%3" for it. Send the whole description to link it as sold, or leave the types out.',
                $bundle->getSku(),
                $shipmentType->value,
                $catalogShipmentType->value,
            ));
        }
    }

    /**
     * @param array<string, mixed> $bundleValues the bundle row's values by attribute code
     * @throws BundleRefusedException when the row states a value that is no type
     */
    private function refuseValuesThatAreNoType(Item $bundle, array $bundleValues): void
    {
        $this->statedTypes($bundle, $bundleValues);
    }

    /**
     * @param array<string, mixed> $bundleValues the bundle row's values by attribute code
     * @return array{0: BundlePriceType|null, 1: BundleShipmentType|null} null where the row states none
     * @throws BundleRefusedException when the row states a value that is no type
     */
    private function statedTypes(Item $bundle, array $bundleValues): array
    {
        $priceType = $bundleValues[DescriptionAttribute::PriceType->value];
        $shipmentType = $bundleValues[DescriptionAttribute::ShipmentType->value];
        return [
            $priceType === null ? null : $this->priceType($bundle, (string) $priceType),
            $shipmentType === null ? null : $this->shipmentType($bundle, (string) $shipmentType),
        ];
    }

    /**
     * @return DescriptionAttribute[]
     */
    private function attributes(bool $onBundleRow): array
    {
        return array_values(array_filter(
            DescriptionAttribute::cases(),
            static fn (DescriptionAttribute $attribute): bool => $attribute->isOnBundleRow() === $onBundleRow,
        ));
    }

    /**
     * @param DescriptionAttribute[] $attributes
     * @return array<string, mixed> by attribute code; null where the row does not state it
     */
    private function values(Item $item, array $attributes): array
    {
        $extension = $item->getExtensionAttributes();
        $values = [];
        foreach ($attributes as $attribute) {
            $value = $extension !== null && method_exists($extension, $attribute->getter())
                ? $extension->{$attribute->getter()}()
                : null;
            $values[$attribute->value] = is_string($value) && trim($value) === '' ? null : $value;
        }
        return $values;
    }

    /**
     * @param array<int, array<string, mixed>> $rowValues each row's values by attribute code
     */
    private function statesAnything(array $rowValues): bool
    {
        foreach ($rowValues as $values) {
            foreach ($values as $value) {
                if ($value !== null) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $bundleValues
     * @param Item[] $components
     * @param array<int, array<string, mixed>> $componentValues
     * @return string[] one entry per row that lacks something, naming the row and the attributes
     */
    private function missing(Item $bundle, array $bundleValues, array $components, array $componentValues): array
    {
        $missing = [];
        $lacking = $this->unstated($bundleValues);
        if ($lacking !== []) {
            $missing[] = sprintf('the bundle row "%s": %s', $bundle->getSku(), implode(', ', $lacking));
        }
        foreach ($components as $component) {
            $lacking = $this->unstated($componentValues[spl_object_id($component)]);
            if ($lacking !== []) {
                $missing[] = sprintf('the line "%s": %s', $component->getSku(), implode(', ', $lacking));
            }
        }
        return $missing;
    }

    /**
     * @param array<string, mixed> $values a row's values by attribute code
     * @return string[] the codes of the attributes the row does not state
     */
    private function unstated(array $values): array
    {
        return array_keys(array_filter($values, static fn ($value): bool => $value === null));
    }

    /**
     * @param array<string, mixed> $values the component's description, every attribute stated
     * @throws BundleRefusedException
     */
    private function component(Item $bundle, Item $component, array $values): ComponentDescription
    {
        $optionId = (int) $values[DescriptionAttribute::OptionId->value];
        $selectionId = (int) $values[DescriptionAttribute::SelectionId->value];
        $selectionPrice = (float) $values[DescriptionAttribute::SelectionPrice->value];
        if ($optionId <= 0 || $selectionId <= 0 || $selectionPrice < 0) {
            throw new BundleRefusedException(RefusalReason::DescriptionValueInvalid, __(
                'The line "%1" of the bundle "%2" names option %3, selection %4 at price %5; ids must be above 0 and the price not below 0.',
                $component->getSku(),
                $bundle->getSku(),
                $optionId,
                $selectionId,
                $selectionPrice,
            ));
        }
        return new ComponentDescription(
            $optionId,
            trim((string) $values[DescriptionAttribute::OptionTitle->value]),
            $selectionId,
            $selectionPrice,
        );
    }

    /**
     * @throws BundleRefusedException
     */
    private function priceType(Item $bundle, string $value): BundlePriceType
    {
        return BundlePriceType::tryFrom($value) ?? throw new BundleRefusedException(RefusalReason::PriceTypeInvalid, __(
            'The bundle "%1" states the price type "%2"; send "dynamic" or "fixed".',
            $bundle->getSku(),
            $value,
        ));
    }

    /**
     * @throws BundleRefusedException
     */
    private function shipmentType(Item $bundle, string $value): BundleShipmentType
    {
        return BundleShipmentType::tryFrom($value) ?? throw new BundleRefusedException(RefusalReason::ShipmentTypeInvalid, __(
            'The bundle "%1" states the shipment type "%2"; send "together" or "separately".',
            $bundle->getSku(),
            $value,
        ));
    }
}
