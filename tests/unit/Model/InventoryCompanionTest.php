<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Model\InstalledPackages;
use Hyva\OrderApiBundles\Model\InventoryCompanion;
use Hyva\OrderApiBundles\Test\Unit\Fixture\CompanionReleases;
use Magento\Framework\Module\Manager as ModuleManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Whether the Inventory companion is recent enough for a linked bundle: its release read from the constant
 * in its code first, else from a release Composer recorded.
 */
class InventoryCompanionTest extends TestCase
{
    #[Test]
    public function noCompanionIsFine(): void
    {
        $companion = $this->companion(enabled: false, constant: CompanionReleases::OLDER, composer: '0.1.0');

        self::assertTrue($companion->isRecentEnough());
    }

    #[Test]
    #[DataProvider('releasesInTheCode')]
    public function theReleaseInTheCodeDecidesWhateverComposerRecorded(string $constant, ?string $version, bool $recentEnough): void
    {
        $companion = $this->companion(enabled: true, constant: $constant, composer: '9.9.9');

        self::assertSame($version, $companion->version());
        self::assertSame($recentEnough, $companion->isRecentEnough());
    }

    public static function releasesInTheCode(): array
    {
        return [
            '0.1.2' => ['CURRENT', '0.1.2', true],
            'newer' => ['NEWER', '0.2.0', true],
            'older' => ['OLDER', '0.1.1', false],
            'no release' => ['BRANCH', null, false],
            'no string' => ['NO_STRING', null, false],
        ];
    }

    #[Test]
    #[DataProvider('releasesComposerRecorded')]
    public function withoutAConstantComposersReleaseDecides(?string $composer, ?string $version, bool $recentEnough): void
    {
        $companion = $this->companion(enabled: true, constant: null, composer: $composer);

        self::assertSame($version, $companion->version());
        self::assertSame($recentEnough, $companion->isRecentEnough());
    }

    public static function releasesComposerRecorded(): array
    {
        return [
            'a tag' => ['0.1.2', '0.1.2', true],
            'a tag with a v' => ['v0.1.3', '0.1.3', true],
            'an older tag' => ['0.1.1', '0.1.1', false],
            'a release candidate' => ['0.1.2-rc1', '0.1.2-rc1', false],
            'a branch' => ['dev-main', null, false],
            'a branch alias' => ['0.1.x-dev', null, false],
            'not known to Composer' => [null, null, false],
        ];
    }

    #[Test]
    public function itAsksForTheCompanionsModuleAndPackage(): void
    {
        $modules = $this->createMock(ModuleManager::class);
        $modules->expects(self::once())->method('isEnabled')->with('Hyva_InventoryOrderReservationMsi')->willReturn(true);
        $packages = $this->createMock(InstalledPackages::class);
        $packages->expects(self::once())->method('prettyVersion')
            ->with('hyva-themes/magento2-inventory-order-reservation-msi')->willReturn('0.1.2');

        // a store whose companion has no version constant yet, whatever this autoloader holds
        $companion = new InventoryCompanion($modules, $packages, 'Hyva\OrderApiBundles\Test\Unit\Fixture\NoSuchCompanion::SOURCE_VERSION');

        self::assertTrue($companion->isRecentEnough());
        self::assertSame('Hyva\InventoryOrderReservationMsi\Model\PackageVersion::SOURCE_VERSION', InventoryCompanion::VERSION_CONSTANT);
    }

    private function companion(bool $enabled, ?string $constant, ?string $composer): InventoryCompanion
    {
        $modules = $this->createMock(ModuleManager::class);
        $modules->method('isEnabled')->willReturnMap([['Hyva_InventoryOrderReservationMsi', $enabled]]);
        $packages = $this->createMock(InstalledPackages::class);
        $packages->method('prettyVersion')->willReturnMap([['hyva-themes/magento2-inventory-order-reservation-msi', $composer]]);
        return new InventoryCompanion(
            $modules,
            $packages,
            $constant === null ? 'Hyva\OrderApiBundles\Test\Unit\Fixture\NoSuchCompanion::SOURCE_VERSION' : CompanionReleases::class . '::' . $constant,
        );
    }
}
