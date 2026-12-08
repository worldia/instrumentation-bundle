<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\Processor;

use OpenTelemetry\SDK\Trace\SpanProcessor\MultiSpanProcessor;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;

/**
 * The processors the tracer provider runs: the services tagged `instrumentation.span_processor` (an application's own, to set an attribute a
 * backend reads when a span starts, say), then the one that exports.
 */
final class SpanProcessorChain
{
    /**
     * @param iterable<SpanProcessorInterface> $others
     */
    public static function create(SpanProcessorInterface $exporting, iterable $others): SpanProcessorInterface
    {
        $others = [...$others];

        return [] === $others ? $exporting : new MultiSpanProcessor(...$others, ...[$exporting]);
    }
}
