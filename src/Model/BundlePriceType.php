<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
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

    public static function fromCatalog(int $priceType): self
    {
        return $priceType === Price::PRICE_TYPE_FIXED ? self::Fixed : self::Dynamic;
    }

    /**
     * The bundle row's `product_calculations`, which invoices and credit memos read.
     */
    public function productCalculations(): int
    {
        return $this === self::Dynamic ? AbstractType::CALCULATE_CHILD : AbstractType::CALCULATE_PARENT;
    }
}
