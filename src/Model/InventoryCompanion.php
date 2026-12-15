<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Model;

use Magento\Framework\Module\Manager as ModuleManager;

/**
 * The Inventory companion of the stock registration package
 * (`hyva-themes/magento2-inventory-order-reservation-msi`). Before 0.1.2 it
 * reads the invoiced, canceled and refunded quantities of a bundle's
 * components wrong, and can reserve the wrong stock for a linked bundle.
 *
 * Its release is read from the constant its code carries, which holds for a
 * branch or path install too, else from a release Composer recorded for a
 * tagged install. Anything else, such as a branch name, counts as unreadable.
 */
class InventoryCompanion
{
    public const MODULE = 'Hyva_InventoryOrderReservationMsi';
    public const PACKAGE = 'hyva-themes/magento2-inventory-order-reservation-msi';
    public const VERSION_CONSTANT = 'Hyva\InventoryOrderReservationMsi\Model\PackageVersion::SOURCE_VERSION';
    public const MINIMUM = '0.1.2';

    public function __construct(
        private readonly ModuleManager $moduleManager,
        private readonly InstalledPackages $installedPackages,
        private readonly string $versionConstant = self::VERSION_CONSTANT,
    ) {
    }

    /**
     * True when the companion is not enabled, or its release is 0.1.2 or newer; false when it is older or
     * its release cannot be read.
     */
    public function isRecentEnough(): bool
    {
        if (!$this->moduleManager->isEnabled(self::MODULE)) {
            return true;
        }
        $version = $this->version();
        return $version !== null && version_compare($version, self::MINIMUM, '>=');
    }

    /**
     * The installed release ("0.1.2"), or null when it cannot be read.
     */
    public function version(): ?string
    {
        $class = strstr($this->versionConstant, '::', true);
        if ($class !== false && class_exists($class) && defined($this->versionConstant)) {
            $value = constant($this->versionConstant);
            return is_string($value) ? $this->release($value) : null;
        }
        return $this->release($this->installedPackages->prettyVersion(self::PACKAGE));
    }

    /**
     * The release in a version string without a leading "v" ("1.2.0", "v1.2.0", "1.2.0-rc1"); null for a
     * branch name ("dev-main", "0.1.x-dev"), an empty answer and anything else.
     */
    private function release(?string $version): ?string
    {
        $trimmed = (string) preg_replace('/^v/i', '', trim((string) $version));
        return preg_match('/^\d+\.\d+(\.\d+){0,2}([-+][0-9A-Za-z.-]+)?$/', $trimmed) === 1 ? $trimmed : null;
    }
}
