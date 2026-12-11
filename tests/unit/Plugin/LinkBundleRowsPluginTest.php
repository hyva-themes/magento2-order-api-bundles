<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Plugin;

use Hyva\OrderApiBundles\Model\BundleRowLinker;
use Hyva\OrderApiBundles\Plugin\LinkBundleRowsPlugin;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class LinkBundleRowsPluginTest extends TestCase
{
    #[Test]
    public function itLinksTheOrderAndHandsItOnToTheSave(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $linker = $this->createMock(BundleRowLinker::class);
        $linker->expects(self::once())->method('link')->with($order);

        $arguments = (new LinkBundleRowsPlugin($linker))->beforeSave($this->createMock(OrderRepositoryInterface::class), $order);

        self::assertSame([$order], $arguments);
    }

    #[Test]
    public function aRefusalStopsTheSave(): void
    {
        $linker = $this->createMock(BundleRowLinker::class);
        $linker->method('link')->willThrowException(new LocalizedException(__('refused')));

        $this->expectException(LocalizedException::class);
        (new LinkBundleRowsPlugin($linker))->beforeSave(
            $this->createMock(OrderRepositoryInterface::class),
            $this->createMock(OrderInterface::class),
        );
    }
}
