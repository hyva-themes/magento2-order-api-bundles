<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Api\Data\CapabilitiesInterface;
use Hyva\OrderApiBundles\Model\CapabilitiesService;
use Hyva\OrderApiBundles\Model\Data\Capabilities;
use Hyva\OrderApiBundles\Model\Data\CapabilitiesFactory;
use Hyva\OrderApiBundles\Model\InstalledPackages;
use Hyva\OrderApiBundles\Model\InventoryCompanion;
use Hyva\OrderApiBundles\Model\PackageVersion;
use Magento\Framework\Api\AttributeTypeResolverInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Cache\FrontendInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Reflection\CustomAttributesProcessor;
use Magento\Framework\Reflection\DataObjectProcessor;
use Magento\Framework\Reflection\ExtensionAttributesProcessor;
use Magento\Framework\Reflection\FieldNamer;
use Magento\Framework\Reflection\MethodsMap;
use Magento\Framework\Reflection\TypeCaster;
use Magento\Framework\Reflection\TypeProcessor;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class CapabilitiesServiceTest extends TestCase
{
    private const ATTRIBUTES = [
        'bundle_price_type', 'bundle_shipment_type', 'bundle_option_id', 'bundle_option_title', 'bundle_selection_id', 'bundle_selection_price',
    ];

    protected function tearDown(): void
    {
        (new ReflectionProperty(ObjectManager::class, '_instance'))->setValue(null, null);
    }

    #[Test]
    public function itAnswersTheInstalledVersionAndEveryDescriptionAttribute(): void
    {
        $answer = $this->service('0.1.0')->get();

        self::assertSame('0.1.0', $answer->getVersion());
        self::assertSame(self::ATTRIBUTES, $answer->getAttributes());
    }

    #[Test]
    public function aPackageComposerDidNotInstallAnswersUnknown(): void
    {
        self::assertSame('unknown', $this->service(null)->get()->getVersion());
    }

    #[Test]
    #[DataProvider('companions')]
    public function itSaysWhetherTheInventoryCompanionIsRecentEnough(bool $recentEnough): void
    {
        self::assertSame($recentEnough, $this->service('0.1.1', $recentEnough)->get()->getCompanionOk());
    }

    public static function companions(): array
    {
        return ['none or recent enough' => [true], 'too old or unreadable' => [false]];
    }

    /**
     * Rendered by Magento's own output processor: the keys a 0.1.0 client reads come first and unchanged,
     * and `companion_ok` is there when it is false too.
     */
    #[Test]
    #[DataProvider('companions')]
    public function theWebApiAnswersTheSameKeysAsBeforeAndThenCompanionOk(bool $recentEnough): void
    {
        $output = $this->outputProcessor()->buildOutputDataArray(
            $this->service('0.1.1', $recentEnough)->get(),
            CapabilitiesInterface::class,
        );

        self::assertSame(['version' => '0.1.1', 'attributes' => self::ATTRIBUTES, 'companion_ok' => $recentEnough], $output);
    }

    private function service(?string $installed, bool $companionOk = true): CapabilitiesService
    {
        $packages = $this->createMock(InstalledPackages::class);
        $packages->method('prettyVersion')->with('hyva-themes/magento2-order-api-bundles')->willReturn($installed);
        $factory = $this->createMock(CapabilitiesFactory::class);
        $factory->method('create')->willReturnCallback(
            static fn (array $data): Capabilities => new Capabilities($data['version'], $data['attributes'], $data['companionOk']),
        );
        $companion = $this->createMock(InventoryCompanion::class);
        $companion->method('isRecentEnough')->willReturn($companionOk);
        return new CapabilitiesService($factory, new PackageVersion($packages), $companion);
    }

    /**
     * The processor the web API renders a service's answer with, over an empty cache. The methods map asks
     * the object manager for its serializer and the type processor for its name finder.
     */
    private function outputProcessor(): DataObjectProcessor
    {
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnCallback(
            static fn (string $type): object => $type === SerializerInterface::class ? new Json() : new $type(),
        );
        ObjectManager::setInstance($objectManager);
        $cache = $this->createMock(FrontendInterface::class);
        $cache->method('load')->willReturn(false);
        $fieldNamer = new FieldNamer();
        return new DataObjectProcessor(
            new MethodsMap($cache, new TypeProcessor(), $this->createMock(AttributeTypeResolverInterface::class), $fieldNamer),
            new TypeCaster(new Json()),
            $fieldNamer,
            $this->createMock(CustomAttributesProcessor::class),
            $this->createMock(ExtensionAttributesProcessor::class),
        );
    }
}
