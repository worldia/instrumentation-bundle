<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Tracing\Processor;

use Instrumentation\Tracing\Processor\SpanProcessorChain;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Tests\Instrumentation\Tracing\Processor\Stub\MarkingSpanProcessor;

final class SpanProcessorChainTest extends TestCase
{
    public function testWithNoOtherProcessorTheExportingOneIsAlone(): void
    {
        $exporting = new SimpleSpanProcessor(new InMemoryExporter());

        $this->assertSame($exporting, SpanProcessorChain::create($exporting, []));
    }

    public function testAProcessorMarksTheSpansTheExportingOneSends(): void
    {
        $exporter = new InMemoryExporter();
        $provider = new TracerProvider(SpanProcessorChain::create(new SimpleSpanProcessor($exporter), new \ArrayIterator([new MarkingSpanProcessor()])));

        $provider->getTracer('t')->spanBuilder('s')->startSpan()->end();

        $this->assertSame('yes', $exporter->getSpans()[0]->getAttributes()->get('marked'));
    }
}
