<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Composer\InstalledVersions;

/**
 * Composer's record of the installed packages, behind a seam the tests replace.
 */
class InstalledPackages
{
    /**
     * The version Composer installed the package at ("1.0.2", "dev-main"), or null when it is not installed.
     */
    public function prettyVersion(string $package): ?string
    {
        return InstalledVersions::isInstalled($package) ? InstalledVersions::getPrettyVersion($package) : null;
    }
}
