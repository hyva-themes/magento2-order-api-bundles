<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Magento\Bundle\Model\Product\Price;
use Magento\Catalog\Model\Product\Type\AbstractType;

/**
 * Which rows of a bundle carry the money: the components (dynamic) or the
 * bundle row (fixed). The backing values are what a client sends in
 * `bundle_price_type`.
 */
enum BundlePriceType: string
{
    case Dynamic = 'dynamic';
    case Fixed = 'fixed';

    /**
     * The bundle row's `product_calculations`, which invoices and credit memos read.
     */
    public function productCalculations(): int
    {
        return $this === self::Dynamic ? AbstractType::CALCULATE_CHILD : AbstractType::CALCULATE_PARENT;
    }

    /**
     * The type a bundle row's stored `product_calculations` names; null for a value that names none.
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- an enum cannot be intercepted
    public static function fromProductCalculations(mixed $stored): ?self
    {
        if (!is_numeric($stored)) {
            return null;
        }
        foreach (self::cases() as $type) {
            if ($type->productCalculations() === (int) $stored) {
                return $type;
            }
        }
        return null;
    }

    /**
     * The type of a bundle product, from its `price_type` attribute: fixed, or else dynamic.
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- an enum cannot be intercepted
    public static function ofProduct(mixed $priceType): self
    {
        return (int) $priceType === Price::PRICE_TYPE_FIXED ? self::Fixed : self::Dynamic;
    }
}
