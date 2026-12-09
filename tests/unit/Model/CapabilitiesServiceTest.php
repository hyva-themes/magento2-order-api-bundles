<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Model\CapabilitiesService;
use Hyva\OrderApiBundles\Model\Data\Capabilities;
use Hyva\OrderApiBundles\Model\Data\CapabilitiesFactory;
use Hyva\OrderApiBundles\Model\InstalledPackages;
use Hyva\OrderApiBundles\Model\PackageVersion;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CapabilitiesServiceTest extends TestCase
{
    #[Test]
    public function it_answers_the_installed_version_and_every_description_attribute(): void
    {
        $answer = $this->service('0.1.0')->get();

        self::assertSame('0.1.0', $answer->getVersion());
        self::assertSame(
            ['bundle_price_type', 'bundle_shipment_type', 'bundle_option_id', 'bundle_option_title', 'bundle_selection_id', 'bundle_selection_price'],
            $answer->getAttributes(),
        );
    }

    #[Test]
    public function a_package_composer_did_not_install_answers_unknown(): void
    {
        self::assertSame('unknown', $this->service(null)->get()->getVersion());
    }

    private function service(?string $installed): CapabilitiesService
    {
        $packages = $this->createMock(InstalledPackages::class);
        $packages->method('prettyVersion')->with('hyva-themes/magento2-order-api-bundles')->willReturn($installed);
        $factory = $this->createMock(CapabilitiesFactory::class);
        $factory->method('create')->willReturnCallback(
            static fn (array $data): Capabilities => new Capabilities($data['version'], $data['attributes']),
        );
        return new CapabilitiesService($factory, new PackageVersion($packages));
    }
}
