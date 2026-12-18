<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

/**
 * The check that refused a posted bundle, one per distinct check. The backing
 * values are the `reason_code` a refusal answers with: a contract with every
 * client, so a value never changes once released.
 */
enum RefusalReason: string
{
    // The rows
    case BundleNotOnOrder = 'bundle_not_on_order';
    case BundleRowStored = 'bundle_row_stored';
    case NoSelections = 'no_selections';
    case OptionChosenTwice = 'option_chosen_twice';
    case SelectionChosenTwice = 'selection_chosen_twice';
    case ChoiceChanged = 'choice_changed';

    // The description
    case DescriptionIncomplete = 'description_incomplete';
    case DescriptionValueInvalid = 'description_value_invalid';
    case PriceTypeInvalid = 'price_type_invalid';
    case ShipmentTypeInvalid = 'shipment_type_invalid';
    case SelectionNotChosen = 'selection_not_chosen';
    case SelectionNamedTwice = 'selection_named_twice';
    case ChosenSelectionNotSold = 'chosen_selection_not_sold';
    case QtyDiffersFromOptionQty = 'qty_differs_from_option_qty';

    // The quantities
    case BundleQtyNotPositive = 'bundle_qty_not_positive';
    case BundleQtyNotWhole = 'bundle_qty_not_whole';
    case LineQtyNotPositive = 'line_qty_not_positive';
    case QtyPerBundleNotPositive = 'qty_per_bundle_not_positive';
    case QtyPerBundleTooPrecise = 'qty_per_bundle_too_precise';
    case QtyPerBundleNotWhole = 'qty_per_bundle_not_whole';

    // The catalog, for a bundle without a description
    case CatalogBundleNotFound = 'catalog_bundle_not_found';
    case CatalogSelectionNotFound = 'catalog_selection_not_found';
    case CatalogSelectionUnderOtherOption = 'catalog_selection_under_other_option';
    case CatalogSelectionNotSold = 'catalog_selection_not_sold';
    case LineNotACatalogSelection = 'line_not_a_catalog_selection';
    case PriceTypeDiffersFromCatalog = 'price_type_differs_from_catalog';
    case ShipmentTypeDiffersFromCatalog = 'shipment_type_differs_from_catalog';
    case RequiredOptionNotChosen = 'required_option_not_chosen';
    case OptionTakesOneSelection = 'option_takes_one_selection';
    case QtyFixedByCatalog = 'qty_fixed_by_catalog';
}
