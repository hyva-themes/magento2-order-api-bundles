<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Fixture;

/**
 * Releases an installed Inventory companion's code can carry, for the version read to find by constant.
 */
class CompanionReleases
{
    public const CURRENT = '0.1.2';
    public const NEWER = '0.2.0';
    public const OLDER = '0.1.1';
    public const BRANCH = 'dev-main';
    public const NO_STRING = 12;
}
