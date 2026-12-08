<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Tracing\AI;

use Instrumentation\Tracing\AI\GenAiSpans;
use Instrumentation\Tracing\AI\Platform\ContentRecorder;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;

final class GenAiSpansTest extends TestCase
{
    private \ArrayObject $spans;
    private TracerProvider $provider;

    protected function setUp(): void
    {
        $this->spans = new \ArrayObject();
        $this->provider = new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($this->spans)));
    }

    public function testAnAgentRunIsAnInvokeAgentSpan(): void
    {
        $spans = new GenAiSpans($this->provider);

        $spans->startAgent('planner', ['platform.agent.prompt.key' => 'planner'])->end();

        $this->assertSame('invoke_agent planner', $this->spans[0]->getName());
        $this->assertSame('invoke_agent', $this->spans[0]->getAttributes()->get('gen_ai.operation.name'));
        $this->assertSame('planner', $this->spans[0]->getAttributes()->get('gen_ai.agent.name'));
        $this->assertSame('planner', $this->spans[0]->getAttributes()->get('platform.agent.prompt.key'));
    }

    public function testAToolCallIsAnExecuteToolSpanUnderItsParent(): void
    {
        $spans = new GenAiSpans($this->provider, new ContentRecorder(ContentRecorder::CAPTURE_ALWAYS));
        $agent = $spans->startAgent('planner');

        $tool = $spans->startTool('set_origin', 'call_1', ['city' => 'Lisbon'], [], $agent);
        $spans->endTool($tool, ['ok' => true]);
        $agent->end();

        $span = $this->spans[0];
        $this->assertSame('execute_tool set_origin', $span->getName());
        $this->assertSame('call_1', $span->getAttributes()->get('gen_ai.tool.call.id'));
        $this->assertSame('function', $span->getAttributes()->get('gen_ai.tool.type'));
        $this->assertSame('{"city":"Lisbon"}', $span->getAttributes()->get('gen_ai.tool.call.arguments'));
        $this->assertSame('{"ok":true}', $span->getAttributes()->get('gen_ai.tool.call.result'));
        $this->assertSame($this->spans[1]->getSpanId(), $span->getParentSpanId());
    }

    public function testTheContentIsNotCapturedUnlessAskedNorWhatIsExcluded(): void
    {
        foreach ([new GenAiSpans($this->provider), new GenAiSpans($this->provider, new ContentRecorder(ContentRecorder::CAPTURE_ALWAYS, exclude: ['tool_arguments', 'tool_results']))] as $spans) {
            $spans->endTool($spans->startTool('t', 'c', ['a' => 1]), 'result');
        }

        foreach ($this->spans as $span) {
            $this->assertNull($span->getAttributes()->get('gen_ai.tool.call.arguments'));
            $this->assertNull($span->getAttributes()->get('gen_ai.tool.call.result'));
        }
    }

    public function testAFailedToolCallIsAnErrorSpan(): void
    {
        $spans = new GenAiSpans($this->provider);

        $spans->endTool($spans->startTool('t', 'c'), null, new \RuntimeException('boom'));

        $this->assertSame(StatusCode::STATUS_ERROR, $this->spans[0]->getStatus()->getCode());
        $this->assertSame(\RuntimeException::class, $this->spans[0]->getAttributes()->get('error.type'));
    }

    public function testAFailureKeepsItsMessageOutOfTheSpanUnlessTheContentIsCaptured(): void
    {
        $error = new \RuntimeException('SQLSTATE: bound value token-123');
        (new GenAiSpans($this->provider))->endTool((new GenAiSpans($this->provider))->startTool('t', 'c'), null, $error);
        $captured = new GenAiSpans($this->provider, new ContentRecorder(ContentRecorder::CAPTURE_ALWAYS));
        $captured->endTool($captured->startTool('t', 'c'), null, $error);

        $this->assertSame('', $this->spans[0]->getStatus()->getDescription());
        $this->assertSame([], $this->spans[0]->getEvents());
        $this->assertSame('SQLSTATE: bound value token-123', $this->spans[1]->getStatus()->getDescription());
    }
}
