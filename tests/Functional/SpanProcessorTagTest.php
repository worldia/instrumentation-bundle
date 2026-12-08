<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Functional;

use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\SDK\Common\Export\InMemoryStorageManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SpanProcessorTagTest extends KernelTestCase
{
    protected function setUp(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir().'/instrumentation-bundle-tests');
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    public function testAProcessorTaggedByTheApplicationSeesTheSpans(): void
    {
        InMemoryStorageManager::spans()->exchangeArray([]);
        self::bootKernel();
        $container = self::getContainer();

        $container->get(TracerProviderInterface::class)->getTracer('test')->spanBuilder('marked-by-a-tag')->startSpan()->end();
        $container->get('services_resetter')->reset();

        $spans = array_values(InMemoryStorageManager::spans()->getArrayCopy());
        $this->assertSame('yes', $spans[0]->getAttributes()->get('marked'));
    }
}
