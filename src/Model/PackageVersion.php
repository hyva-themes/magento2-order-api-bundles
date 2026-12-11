<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

/**
 * This package's version as Composer installed it: the tag the store's
 * composer.lock resolved ("1.0.2"), or the branch of a development install
 * ("dev-main"). "unknown" when the module was not installed through Composer.
 */
class PackageVersion
{
    public const PACKAGE = 'hyva-themes/magento2-order-api-bundles';
    public const UNKNOWN = 'unknown';

    public function __construct(
        private readonly InstalledPackages $installedPackages,
    ) {
    }

    public function get(): string
    {
        return $this->installedPackages->prettyVersion(self::PACKAGE) ?? self::UNKNOWN;
    }
}
