<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\AI;

use Instrumentation\Tracing\AI\Platform\ContentRecorder;
use Instrumentation\Tracing\TracerAwareTrait;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Context;

/**
 * The GenAI conventions' agent and tool spans, for code that runs an agent loop itself (a runner that builds its toolbox per run, which the
 * `ai.agent` and `ai.toolbox` decorations cannot reach): `invoke_agent {name}` around a run, `execute_tool {name}` around each tool call,
 * with the conventions' attributes and, where `tracing.ai.content` captures it, the call's arguments and result. The caller adds what is
 * its own to the span it gets back, and ends it.
 */
final class GenAiSpans
{
    use TracerAwareTrait;

    public function __construct(TracerProviderInterface $tracerProvider, private readonly ContentRecorder|null $content = null)
    {
        $this->tracerProvider = $tracerProvider;
    }

    /**
     * A run of an agent: a child of the active span, not made active (activate it around the run to nest what it does under it).
     *
     * @param array<non-empty-string, bool|int|float|string> $attributes
     */
    public function startAgent(string $name, array $attributes = []): SpanInterface
    {
        return $this->getTracer()
            ->spanBuilder('invoke_agent '.$name) // @phpstan-ignore-line
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttributes(['gen_ai.operation.name' => 'invoke_agent', 'gen_ai.agent.name' => $name] + $attributes)
            ->startSpan();
    }

    /**
     * A call of a tool, a child of `$parent` (the active span when none). The arguments are put on it where the content is captured.
     *
     * @param array<array-key, mixed>                        $arguments
     * @param array<non-empty-string, bool|int|float|string> $attributes
     */
    public function startTool(string $name, string $callId, array $arguments = [], array $attributes = [], SpanInterface|null $parent = null): SpanInterface
    {
        $span = $this->getTracer()
            ->spanBuilder('execute_tool '.$name) // @phpstan-ignore-line
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setParent($parent?->storeInContext(Context::getCurrent()) ?? Context::getCurrent())
            ->setAttributes(['gen_ai.operation.name' => 'execute_tool', 'gen_ai.tool.name' => $name, 'gen_ai.tool.call.id' => $callId, 'gen_ai.tool.type' => 'function'] + $attributes)
            ->startSpan();

        if (true === $this->content?->capturing() && $span->isRecording()) {
            foreach ($this->content->toolArguments($arguments) as $attribute => $value) {
                $span->setAttribute($attribute, $value);
            }
        }

        return $span;
    }

    /** The call is over: its result where the content is captured, `error.type` and an error status when it failed. The span ends. */
    public function endTool(SpanInterface $span, mixed $result = null, \Throwable|null $error = null): void
    {
        if ($span->isRecording()) {
            if (null !== $error) {
                $span->setAttribute('error.type', $error::class);
                // The message and the trace of an exception can hold the call's arguments (a query's bound values): only where the content is captured.
                if (true === $this->content?->capturing()) {
                    $span->recordException($error);
                    $span->setStatus(StatusCode::STATUS_ERROR, $error->getMessage());
                } else {
                    $span->setStatus(StatusCode::STATUS_ERROR);
                }
            } elseif (true === $this->content?->capturing() && null !== $result) {
                foreach ($this->content->toolResult($result) as $attribute => $value) {
                    $span->setAttribute($attribute, $value);
                }
            }
        }
        $span->end();
    }
}
