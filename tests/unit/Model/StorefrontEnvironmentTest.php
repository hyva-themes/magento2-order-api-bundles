<?php
/**
 * Hyvä Themes - https://hyva.io
 * Copyright © Hyvä Themes 2020-present. All rights reserved.
 * See COPYING.txt for license details.
 */

declare(strict_types=1);

namespace Hyva\OrderApiBundles\Test\Unit\Model;

use Hyva\OrderApiBundles\Model\StorefrontEnvironment;
use Magento\Store\Model\App\Emulation;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Work runs in the store view's storefront environment, which is put back after it, whatever throws.
 */
class StorefrontEnvironmentTest extends TestCase
{
    /** @var string[] what the emulation and the work were asked, in order */
    private array $calls = [];

    #[Test]
    public function theWorkRunsBetweenTheStartAndTheEndOfTheEmulation(): void
    {
        $answer = $this->environment()->run(3, function (): string {
            $this->calls[] = 'work';
            return 'done';
        });

        self::assertSame('done', $answer);
        self::assertSame(['start 3 frontend', 'work', 'stop'], $this->calls);
    }

    #[Test]
    public function theEnvironmentIsPutBackWhenTheWorkThrows(): void
    {
        $work = static fn () => throw new RuntimeException('connection lost');
        try {
            $this->environment()->run(3, $work);
            self::fail('the exception reaches the caller');
        } catch (RuntimeException $e) {
            self::assertSame('connection lost', $e->getMessage());
        }

        self::assertSame(['start 3 frontend', 'stop'], $this->calls);
    }

    #[Test]
    public function theEnvironmentIsPutBackWhenStartingTheEmulationThrows(): void
    {
        try {
            $this->environment(new RuntimeException('locale not found'))->run(3, function (): void {
                $this->calls[] = 'work';
            });
            self::fail('the exception reaches the caller');
        } catch (RuntimeException $e) {
            self::assertSame('locale not found', $e->getMessage());
        }

        self::assertSame(['start 3 frontend', 'stop'], $this->calls);
    }

    #[Test]
    public function withoutAStoreViewTheWorkRunsInTheEnvironmentOfTheCall(): void
    {
        $this->environment()->run(0, function (): void {
            $this->calls[] = 'work';
        });

        self::assertSame(['work'], $this->calls);
    }

    private function environment(?Throwable $startThrows = null): StorefrontEnvironment
    {
        $emulation = $this->createMock(Emulation::class);
        $emulation->method('startEnvironmentEmulation')->willReturnCallback(
            function (int $storeId, string $area, bool $force) use ($startThrows): void {
                self::assertTrue($force);
                $this->calls[] = 'start ' . $storeId . ' ' . $area;
                if ($startThrows !== null) {
                    throw $startThrows;
                }
            },
        );
        $emulation->method('stopEnvironmentEmulation')->willReturnCallback(function () use ($emulation): Emulation {
            $this->calls[] = 'stop';
            return $emulation;
        });
        return new StorefrontEnvironment($emulation);
    }
}
