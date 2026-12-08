<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Tracing\AI\Platform;

use Instrumentation\OnDemand\OnDemandTrigger;
use Instrumentation\Tracing\AI\Platform\ContentRecorder;
use Instrumentation\Tracing\Bridge\MainSpanContext;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ChoiceResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ContentRecorderTest extends TestCase
{
    public function testNothingIsCapturedByDefault(): void
    {
        $this->assertFalse((new ContentRecorder())->capturing());
        $this->assertFalse((new ContentRecorder(ContentRecorder::CAPTURE_ON_DEMAND))->capturing(), 'on demand with no trigger');
        $this->assertTrue((new ContentRecorder(ContentRecorder::CAPTURE_ALWAYS))->capturing());
    }

    /** @param array<string, list<string>> $filter `whitelist` and `blacklist` of the kind */
    private function recorder(string $capture, string|null $kind, string|null $subject, array $filter = [], OnDemandTrigger|null $trigger = null): ContentRecorder
    {
        $main = new MainSpanContext();
        if (null !== $kind) {
            $main->setOperationSubject($kind, $subject);
        }

        return new ContentRecorder($capture, 4000, $trigger, [], $main, null === $kind ? [] : [$kind => $filter]);
    }

    private function tokenTrigger(): OnDemandTrigger
    {
        $trigger = new OnDemandTrigger('s3cret', 'X-Trace-Token');
        $trigger->onRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create('/', 'GET', [], [], [], ['HTTP_X_TRACE_TOKEN' => 's3cret']), HttpKernelInterface::MAIN_REQUEST));

        return $trigger;
    }

    public function testAWhitelistedMessageIsCapturedOnDemandWithoutAToken(): void
    {
        $filter = ['whitelist' => ['^Platform\\\\ReferenceData\\\\']];

        $this->assertTrue($this->recorder('on_demand', 'message', 'Platform\\ReferenceData\\Domain\\Message\\GenerateKeySellingPointsMessage', $filter)->capturing());
        $this->assertFalse($this->recorder('on_demand', 'message', 'Platform\\Planning\\TripMessage', $filter)->capturing(), 'another message stays on demand');
        $this->assertFalse($this->recorder('on_demand', 'message', null, $filter)->capturing(), 'no subject, nothing to match');
        $this->assertFalse($this->recorder('on_demand', null, null, $filter)->capturing(), 'no operation');
    }

    public function testEachKindHasItsOwnFiltersMatchedOnItsOwnSubject(): void
    {
        $whitelist = ['whitelist' => ['^/internal/']];
        $recorder = new ContentRecorder('on_demand', 4000, null, [], $this->mainFor('request', '/internal/jobs'), ['request' => $whitelist]);
        $this->assertTrue($recorder->capturing(), 'a request, by its path');

        $recorder = new ContentRecorder('on_demand', 4000, null, [], $this->mainFor('command', '/internal/jobs'), ['request' => $whitelist]);
        $this->assertFalse($recorder->capturing(), 'the request filter does not apply to a command');

        $recorder = new ContentRecorder('on_demand', 4000, null, [], $this->mainFor('command', 'app:reference:enrich'), ['command' => ['whitelist' => ['^app:reference:']]]);
        $this->assertTrue($recorder->capturing(), 'a command, by its name');
    }

    private function mainFor(string $kind, string $subject): MainSpanContext
    {
        $main = new MainSpanContext();
        $main->setOperationSubject($kind, $subject);

        return $main;
    }

    public function testTheOnDemandTokenCapturesARequestNoWhitelistNames(): void
    {
        $this->assertTrue($this->recorder('on_demand', 'request', '/api/planning', ['whitelist' => ['^/internal/']], $this->tokenTrigger())->capturing());
    }

    public function testABlacklistedOperationIsNeverCapturedNotEvenWithTheToken(): void
    {
        $filter = ['blacklist' => ['^/api/payments']];

        $this->assertFalse($this->recorder('always', 'request', '/api/payments/charge', $filter)->capturing());
        $this->assertTrue($this->recorder('always', 'request', '/api/planning', $filter)->capturing());
        $this->assertFalse($this->recorder('on_demand', 'request', '/api/payments/charge', $filter, $this->tokenTrigger())->capturing(), 'the privacy switch wins over the operator');
        $this->assertFalse($this->recorder('on_demand', 'request', '/api/payments/charge', ['whitelist' => ['^/api/'], 'blacklist' => ['^/api/payments']])->capturing(), 'and over the whitelist');
    }

    public function testABlacklistPatternThatDoesNotCompileFailsClosed(): void
    {
        // `|` is the delimiter: this pattern is invalid. The container refuses it; a recorder built by hand must not capture what it was told to hide.
        $filter = ['blacklist' => ['^/api/(payments|billing)']];

        $this->assertFalse($this->recorder('always', 'request', '/api/payments/charge', $filter)->capturing());
        $this->assertFalse($this->recorder('always', 'request', '/api/anything', $filter)->capturing(), 'an invalid blacklist hides the whole kind');
    }

    public function testAWhitelistPatternThatDoesNotCompileMatchesNothing(): void
    {
        $this->assertFalse($this->recorder('on_demand', 'message', 'App\\Message', ['whitelist' => ['^App\\(Message|Other)']])->capturing());
    }

    public function testOffCapturesNothingWhateverTheFiltersSay(): void
    {
        $this->assertFalse($this->recorder('off', 'message', 'App\\Message', ['whitelist' => ['.*']], $this->tokenTrigger())->capturing());
    }

    public function testAConversationIsInTheConventionsMessageFormat(): void
    {
        $bag = new MessageBag(
            Message::forSystem('Be brief.'),
            Message::ofUser('Where to in May?'),
            Message::ofAssistant('Lisbon.'),
        );

        $attributes = (new ContentRecorder(ContentRecorder::CAPTURE_ALWAYS))->input($bag);

        $this->assertSame([['type' => 'text', 'content' => 'Be brief.']], json_decode($attributes['gen_ai.system_instructions'], true));
        $this->assertSame([
            ['role' => 'user', 'parts' => [['type' => 'text', 'content' => 'Where to in May?']]],
            ['role' => 'assistant', 'parts' => [['type' => 'text', 'content' => 'Lisbon.']]],
        ], json_decode($attributes['gen_ai.input.messages'], true));
    }

    public function testAPlainStringIsAUserMessageAndNoSystemInstructionsAreInvented(): void
    {
        $attributes = (new ContentRecorder())->input('Hello');

        $this->assertSame([['role' => 'user', 'parts' => [['type' => 'text', 'content' => 'Hello']]]], json_decode($attributes['gen_ai.input.messages'], true));
        $this->assertArrayNotHasKey('gen_ai.system_instructions', $attributes);
    }

    public function testAnImageIsNamedNeverPutIn(): void
    {
        $bag = new MessageBag(new UserMessage(new Text('What is this?'), new ImageUrl('https://example.com/a.png')));

        $parts = json_decode((new ContentRecorder())->input($bag)['gen_ai.input.messages'], true)[0]['parts'];

        $this->assertSame(['type' => 'text', 'content' => 'What is this?'], $parts[0]);
        $this->assertSame(['type' => 'blob', 'modality' => 'image'], $parts[1]);
    }

    public function testATextIsCutAtTheMaximum(): void
    {
        $attributes = (new ContentRecorder(maxLength: 10))->input(str_repeat('a', 50));

        $this->assertSame(str_repeat('a', 10).'...', json_decode($attributes['gen_ai.input.messages'], true)[0]['parts'][0]['content']);
    }

    public function testAConversationTooLongForAnAttributeLosesItsOldestMessages(): void
    {
        $messages = [];
        for ($i = 0; $i < 40; ++$i) {
            $messages[] = Message::ofUser(str_repeat((string) ($i % 10), 3000));
        }

        $decoded = json_decode((new ContentRecorder(maxLength: 3000))->input(new MessageBag(...$messages))['gen_ai.input.messages'], true);

        $this->assertLessThan(40, \count($decoded));
        $this->assertSame(str_repeat('9', 3000), end($decoded)['parts'][0]['content'], 'the latest message is kept');
    }

    public function testToolCallsAndTheirAnswersAreParts(): void
    {
        $call = new ToolCall('call_1', 'weather', ['city' => 'Lisbon']);
        $bag = new MessageBag(
            Message::ofUser('Weather?'),
            Message::ofAssistant(new ToolCallResult([$call])),
            Message::ofToolCall($call, '18C'),
        );

        $messages = json_decode((new ContentRecorder())->input($bag)['gen_ai.input.messages'], true);

        $this->assertSame(['type' => 'tool_call', 'id' => 'call_1', 'name' => 'weather', 'arguments' => ['city' => 'Lisbon']], $messages[1]['parts'][0]);
        $this->assertSame(['role' => 'tool', 'parts' => [['type' => 'tool_call_response', 'id' => 'call_1', 'response' => '18C']]], $messages[2]);
    }

    public function testAnAnswerHasItsFinishReason(): void
    {
        $recorder = new ContentRecorder();

        $text = json_decode($recorder->output(new TextResult('Lisbon.'))['gen_ai.output.messages'], true);
        $this->assertSame([['role' => 'assistant', 'parts' => [['type' => 'text', 'content' => 'Lisbon.']], 'finish_reason' => 'stop']], $text);

        $tool = json_decode($recorder->output(new ToolCallResult([new ToolCall('c', 'weather', [])]))['gen_ai.output.messages'], true);
        $this->assertSame('tool_call', $tool[0]['finish_reason']);
        $this->assertSame('weather', $tool[0]['parts'][0]['name']);

        $object = json_decode($recorder->output(new ObjectResult(['city' => 'Lisbon']))['gen_ai.output.messages'], true);
        $this->assertSame('{"city":"Lisbon"}', $object[0]['parts'][0]['content']);
    }

    public function testEveryChoiceIsAMessage(): void
    {
        $result = new ChoiceResult([new TextResult('a'), new TextResult('b')]);

        $this->assertCount(2, json_decode((new ContentRecorder())->output($result)['gen_ai.output.messages'], true));
        $this->assertSame(['stop', 'stop'], ContentRecorder::finishReasons($result));
    }

    public function testWhatIsExcludedIsLeftOut(): void
    {
        $call = new ToolCall('call_1', 'weather', ['city' => 'Lisbon']);
        $bag = new MessageBag(Message::forSystem('Secret.'), Message::ofUser('Weather?'), Message::ofAssistant(new ToolCallResult([$call])), Message::ofToolCall($call, '18C'));

        $attributes = (new ContentRecorder(exclude: ['system_instructions', 'tool_arguments', 'tool_results']))->input($bag);

        $this->assertArrayNotHasKey('gen_ai.system_instructions', $attributes);
        $messages = json_decode($attributes['gen_ai.input.messages'], true);
        $this->assertSame(['type' => 'tool_call', 'id' => 'call_1', 'name' => 'weather'], $messages[1]['parts'][0]);
        $this->assertSame('[left out]', $messages[2]['parts'][0]['response']);
    }

    public function testNoArgumentIsAnObjectAndAResultOfAnUnknownKindIsNotInvented(): void
    {
        $recorder = new ContentRecorder();

        $call = $recorder->output(new ToolCallResult([new ToolCall('c', 'now', [])]))['gen_ai.output.messages'];
        $this->assertStringContainsString('"arguments":{}', $call);

        $stream = new \Symfony\AI\Platform\Result\StreamResult((static function () {
            yield 'a';
        })());
        $this->assertSame([], $recorder->output($stream));
        $this->assertSame([], ContentRecorder::finishReasons($stream));
    }

    public function testAToolResultIsBoundedWhateverItIs(): void
    {
        $recorder = new ContentRecorder(maxLength: 200);
        $huge = array_fill(0, 100_000, ['nested' => ['a' => ['b' => ['c' => ['d' => ['e' => 'too deep']]]]]]);

        $result = $recorder->toolResult($huge)['gen_ai.tool.call.result'];

        $this->assertLessThanOrEqual(203, mb_strlen($result), 'cut at max_length');
        $this->assertStringContainsString('"0":', $result);

        $full = (new ContentRecorder(maxLength: 100_000))->toolResult($huge)['gen_ai.tool.call.result'];
        $this->assertStringContainsString('"...":"99950 more"', $full, 'a list keeps its first entries');
        $this->assertStringContainsString('"[...]"', $full, 'nesting stops');
    }

    public function testAnObjectIsItsClassNeverItsProperties(): void
    {
        $object = new class implements \JsonSerializable {
            public string $secret = 'token-123';

            public function jsonSerialize(): never
            {
                throw new \LogicException('would reach the database');
            }
        };

        $result = (new ContentRecorder())->toolResult(['entity' => $object, 'ok' => 1])['gen_ai.tool.call.result'];

        $this->assertStringContainsString('"entity":"[JsonSerializable@anonymous]"', $result);
        $this->assertStringNotContainsString('token-123', $result);
    }
}
