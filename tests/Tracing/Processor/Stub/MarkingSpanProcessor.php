<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Tracing\Processor\Stub;

use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\ReadWriteSpanInterface;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;

final class MarkingSpanProcessor implements SpanProcessorInterface
{
    public function onStart(ReadWriteSpanInterface $span, ContextInterface $parentContext): void
    {
        $span->setAttribute('marked', 'yes');
    }

    public function onEnd(ReadableSpanInterface $span): void
    {
    }

    public function forceFlush(CancellationInterface|null $cancellation = null): bool
    {
        return true;
    }

    public function shutdown(CancellationInterface|null $cancellation = null): bool
    {
        return true;
    }
}
