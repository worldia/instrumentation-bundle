<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Tracing\AI\Platform;

use Instrumentation\Semantics\Attribute\PlatformAttributeProvider;
use Instrumentation\Semantics\OperationName\PlatformOperationNameResolver;
use Instrumentation\Tracing\AI\Platform\ContentRecorder;
use Instrumentation\Tracing\AI\Platform\TracingPlatform;
use Instrumentation\Tracing\AI\Sampling\OperationNameVoter;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

class TracingPlatformTest extends TestCase
{
    private \ArrayObject $spans;
    private TracerProvider $tracerProvider;

    protected function setUp(): void
    {
        $this->spans = new \ArrayObject();
        $this->tracerProvider = new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($this->spans)));
    }

    public function testItCreatesASpanWithCorrectNameAndKind(): void
    {
        $platform = $this->buildPlatform('gemini');

        $platform->invoke('gemini-2.5-pro', 'Hello')->asText();

        $this->assertCount(1, $this->spans);
        $this->assertSame('chat gemini-2.5-pro', $this->spans[0]->getName(), 'the operation and the model, as the conventions name a span');
        $this->assertSame(SpanKind::KIND_CLIENT, $this->spans[0]->getKind());
    }

    public function testItSetsGenAiAttributes(): void
    {
        $platform = $this->buildPlatform('perplexity');

        $platform->invoke('sonar', 'Hello')->asText();

        $attributes = $this->spans[0]->getAttributes()->toArray();
        $this->assertSame('chat', $attributes['gen_ai.operation.name']);
        $this->assertSame('perplexity', $attributes['ai.platform.name']);
        $this->assertSame(['stop'], $attributes['gen_ai.response.finish_reasons']);
        $this->assertSame('sonar', $attributes['gen_ai.request.model']);
    }

    public function testItAcceptsAModelInstance(): void
    {
        $platform = $this->buildPlatform('openai');

        $platform->invoke(new Model('gpt-4o'), 'Hello')->asText();

        $attributes = $this->spans[0]->getAttributes()->toArray();
        $this->assertSame('gpt-4o', $attributes['gen_ai.request.model']);
    }

    public function testItActivatesTheSpanSoInnerWorkNestsUnderIt(): void
    {
        $capturedSpanId = null;

        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willReturn(new TextResult('response'));
        $converter->method('getTokenUsageExtractor')->willReturn(null);
        $deferred = new DeferredResult($converter, new InMemoryRawResult());

        $inner = $this->createStub(PlatformInterface::class);
        // Whatever the wrapped platform does (e.g. the outbound HTTP request to the provider) must see the
        // gen_ai span as the active span, so its own spans nest under it.
        $inner->method('invoke')->willReturnCallback(static function () use (&$capturedSpanId, $deferred): DeferredResult {
            $capturedSpanId = Span::getCurrent()->getContext()->getSpanId();

            return $deferred;
        });

        $platform = new TracingPlatform($inner, $this->tracerProvider, new PlatformOperationNameResolver(), new PlatformAttributeProvider(), 'openai', new OperationNameVoter([]));

        $platform->invoke('gpt-4o', 'Hello')->asText();

        $this->assertSame($this->spans[0]->getContext()->getSpanId(), $capturedSpanId, 'Inner invocation must run with the gen_ai span active');
    }

    public function testSpanEndsOnlyAfterResultIsConsumed(): void
    {
        $platform = $this->buildPlatform('gemini');

        $result = $platform->invoke('gemini-2.5-pro', 'Hello');

        $this->assertCount(0, $this->spans, 'Span must not end before result is consumed');

        $result->asText();

        $this->assertCount(1, $this->spans);
    }

    public function testItSetsStatusOkOnSuccess(): void
    {
        $platform = $this->buildPlatform('gemini');

        $platform->invoke('gemini-2.5-pro', 'Hello')->asText();

        $this->assertSame(StatusCode::STATUS_OK, $this->spans[0]->getStatus()->getCode());
    }

    public function testItEndsSpanWhenResultIsNeverConsumed(): void
    {
        $platform = $this->buildPlatform('gemini');

        $result = $platform->invoke('gemini-2.5-pro', 'Hello');
        $this->assertCount(0, $this->spans, 'Span must not end before the result is consumed');

        // Drop the result without consuming it: the converter's destructor must
        // end the span so it is exported rather than leaked.
        unset($result);
        gc_collect_cycles();

        $this->assertCount(1, $this->spans);
    }

    public function testItAddsTokenUsageAttributesFromExtractor(): void
    {
        $extractor = $this->createStub(TokenUsageExtractorInterface::class);
        $extractor->method('extract')->willReturn(new TokenUsage(promptTokens: 150, completionTokens: 42));

        $platform = $this->buildPlatform('gemini', $extractor);

        $platform->invoke('gemini-2.5-pro', 'Hello')->asText();

        $attributes = $this->spans[0]->getAttributes()->toArray();
        $this->assertSame(150, $attributes['gen_ai.usage.input_tokens']);
        $this->assertSame(42, $attributes['gen_ai.usage.output_tokens']);
    }

    public function testItDoesNotSetTokenAttributesWhenExtractorReturnsNull(): void
    {
        $extractor = $this->createStub(TokenUsageExtractorInterface::class);
        $extractor->method('extract')->willReturn(null);

        $platform = $this->buildPlatform('gemini', $extractor);

        $platform->invoke('gemini-2.5-pro', 'Hello')->asText();

        $attributes = $this->spans[0]->getAttributes()->toArray();
        $this->assertArrayNotHasKey('gen_ai.usage.input_tokens', $attributes);
        $this->assertArrayNotHasKey('gen_ai.usage.output_tokens', $attributes);
    }

    public function testItDoesNotSetTokenAttributesWhenNoExtractor(): void
    {
        $platform = $this->buildPlatform('gemini');

        $platform->invoke('gemini-2.5-pro', 'Hello')->asText();

        $attributes = $this->spans[0]->getAttributes()->toArray();
        $this->assertArrayNotHasKey('gen_ai.usage.input_tokens', $attributes);
        $this->assertArrayNotHasKey('gen_ai.usage.output_tokens', $attributes);
    }

    public function testItEndsSpanWithErrorStatusWhenPlatformThrows(): void
    {
        $inner = $this->createStub(PlatformInterface::class);
        $inner->method('invoke')->willThrowException(new \RuntimeException('API unreachable'));

        $platform = new TracingPlatform($inner, $this->tracerProvider, new PlatformOperationNameResolver(), new PlatformAttributeProvider(), 'gemini', new OperationNameVoter([]));

        try {
            $platform->invoke('gemini-2.5-pro', 'Hello');
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException) {
        }

        $this->assertCount(1, $this->spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $this->spans[0]->getStatus()->getCode());
    }

    public function testItEndsSpanWithErrorStatusWhenConverterThrows(): void
    {
        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willThrowException(new \RuntimeException('Bad response'));
        $converter->method('getTokenUsageExtractor')->willReturn(null);

        $inner = $this->createStub(PlatformInterface::class);
        $inner->method('invoke')->willReturn(new DeferredResult($converter, new InMemoryRawResult()));

        $platform = new TracingPlatform($inner, $this->tracerProvider, new PlatformOperationNameResolver(), new PlatformAttributeProvider(), 'gemini', new OperationNameVoter([]));

        try {
            $platform->invoke('gemini-2.5-pro', 'Hello')->asText();
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException) {
        }

        $this->assertCount(1, $this->spans);
        $this->assertSame(StatusCode::STATUS_ERROR, $this->spans[0]->getStatus()->getCode());
    }

    public function testItDoesNotTraceBlacklistedModels(): void
    {
        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willReturn(new TextResult('response'));
        $converter->method('getTokenUsageExtractor')->willReturn(null);

        $inner = $this->createStub(PlatformInterface::class);
        $inner->method('invoke')->willReturn(new DeferredResult($converter, new InMemoryRawResult()));

        $platform = new TracingPlatform($inner, $this->tracerProvider, new PlatformOperationNameResolver(), new PlatformAttributeProvider(), 'openai', new OperationNameVoter(['-mini$']));

        $platform->invoke('gpt-4o-mini', 'Hello')->asText();

        $this->assertCount(0, $this->spans);
    }

    public function testTheContentOfACallIsOnItsSpanOnlyWhenCaptured(): void
    {
        $captured = $this->buildPlatform('gemini', content: new ContentRecorder(ContentRecorder::CAPTURE_ALWAYS));
        $captured->invoke('gemini-2.5-pro', 'Hello')->asText();

        $attributes = $this->spans[0]->getAttributes()->toArray();
        $this->assertSame('[{"role":"user","parts":[{"type":"text","content":"Hello"}]}]', $attributes['gen_ai.input.messages']);
        $this->assertSame('[{"role":"assistant","parts":[{"type":"text","content":"response"}],"finish_reason":"stop"}]', $attributes['gen_ai.output.messages']);

        $this->spans->exchangeArray([]);
        foreach ([null, new ContentRecorder()] as $recorder) {
            $this->buildPlatform('gemini', content: $recorder)->invoke('gemini-2.5-pro', 'Hello')->asText();
        }
        foreach ($this->spans as $span) {
            $this->assertArrayNotHasKey('gen_ai.input.messages', $span->getAttributes()->toArray());
            $this->assertArrayNotHasKey('gen_ai.output.messages', $span->getAttributes()->toArray());
        }
    }

    public function testTheModelAndTheCacheAndReasoningTokensAreOnTheSpan(): void
    {
        $extractor = $this->createStub(TokenUsageExtractorInterface::class);
        $extractor->method('extract')->willReturn(new TokenUsage(promptTokens: 10, completionTokens: 5, thinkingTokens: 3, cacheCreationTokens: 7, cacheReadTokens: 2, model: 'claude-haiku-5-5-20261201'));
        $this->buildPlatform('anthropic', $extractor)->invoke('claude-haiku-5-5', 'Hello')->asText();

        $attributes = $this->spans[0]->getAttributes()->toArray();
        $this->assertSame('claude-haiku-5-5-20261201', $attributes['gen_ai.response.model']);
        $this->assertSame(19, $attributes['gen_ai.usage.input_tokens'], 'the prompt and its cache, as the conventions count the input');
        $this->assertSame(2, $attributes['gen_ai.usage.cache_read.input_tokens']);
        $this->assertSame(7, $attributes['gen_ai.usage.cache_creation.input_tokens']);
        $this->assertSame(3, $attributes['gen_ai.usage.reasoning.output_tokens']);
    }

    private function buildPlatform(string $system, TokenUsageExtractorInterface|null $extractor = null, ContentRecorder|null $content = null): TracingPlatform
    {
        $converter = $this->createStub(ResultConverterInterface::class);
        $converter->method('convert')->willReturn(new TextResult('response'));
        $converter->method('getTokenUsageExtractor')->willReturn($extractor);

        $inner = $this->createStub(PlatformInterface::class);
        $inner->method('invoke')->willReturn(new DeferredResult($converter, new InMemoryRawResult()));

        return new TracingPlatform($inner, $this->tracerProvider, new PlatformOperationNameResolver(), new PlatformAttributeProvider(), $system, new OperationNameVoter([]), $content);
    }
}
