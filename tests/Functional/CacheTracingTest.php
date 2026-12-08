<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Functional;

use Instrumentation\Tracing\Cache\TracingAdapter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * With `tracing.cache.enabled`, the container's pools are the tracing ones, and what they hold is still theirs.
 */
final class CacheTracingTest extends KernelTestCase
{
    protected function setUp(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir().'/instrumentation-bundle-tests');
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    public function testThePoolsAreTraced(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $app = $container->get('cache.app');
        $this->assertInstanceOf(TracingAdapter::class, $app);
        $this->assertSame('v', $app->get('k', static fn (): string => 'v'));
        $this->assertSame('v', $app->get('k', static fn (): string => 'other'));

        $this->assertNotInstanceOf(TracingAdapter::class, $container->get('cache.system'), 'an excluded pool is not decorated');

        $container->get('services_resetter')->reset();
    }
}
