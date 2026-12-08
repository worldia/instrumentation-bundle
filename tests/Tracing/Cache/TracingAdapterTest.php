<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Tracing\Cache;

use Instrumentation\Tracing\Bridge\MainSpanContext;
use Instrumentation\Tracing\Cache\CacheTally;
use Instrumentation\Tracing\Cache\TracingAdapter;
use Instrumentation\Tracing\Cache\TracingTagAwareAdapter;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

final class TracingAdapterTest extends TestCase
{
    private InMemoryExporter $exporter;
    private TracerProvider $provider;
    private MainSpanContext $mainSpanContext;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter();
        $this->provider = new TracerProvider(new SimpleSpanProcessor($this->exporter));
        $this->mainSpanContext = new MainSpanContext();
    }

    public function testAGetWithACallbackIsAMissThenAHit(): void
    {
        $cache = $this->adapter();
        $main = $this->mainSpan('request');

        $this->assertSame('v', $cache->get('k', static fn (): string => 'v'));
        $this->assertSame('v', $cache->get('k', static fn (): string => 'other'));
        $main->end();

        $spans = $this->spans();
        $this->assertCount(2, $spans['get app']);
        [$miss, $hit] = $spans['get app'];
        $this->assertSame(['app', 'get', 'k', false], $this->read($miss, ['cache.pool', 'cache.operation.name', 'cache.key', 'cache.hit']));
        $this->assertTrue($hit->getAttributes()->get('cache.hit'));

        $request = $spans['request'][0]->getAttributes();
        $this->assertSame(1, $request->get('cache.hits'));
        $this->assertSame(1, $request->get('cache.misses'));
        $this->assertSame(2, $request->get('cache.operations.count'));
    }

    public function testOnlyTheMissesAndTheSlowOperationsAreSpansAllAreCounted(): void
    {
        $cache = $this->adapter(minDurationMs: 50, missesAreSpans: true);
        $main = $this->mainSpan('request');

        $cache->get('k', static fn (): string => 'v'); // a miss: a span
        $cache->get('k', static fn (): string => 'v'); // a fast hit: counted only
        $cache->getItem('k');                          // a fast hit: counted only
        $cache->hasItem('k');
        $main->end();

        $spans = $this->spans();
        $this->assertCount(1, $spans['get app'] ?? []);
        $this->assertArrayNotHasKey('has app', $spans);
        $request = $spans['request'][0]->getAttributes();
        $this->assertSame(4, $request->get('cache.operations.count'));
        $this->assertSame(1, $request->get('cache.operations.spans'));
    }

    public function testWritesAndDeletesAreOperationsOnAKey(): void
    {
        $cache = $this->adapter();
        $main = $this->mainSpan('request');

        $item = $cache->getItem('k');
        $item->set('v');
        $cache->save($item);
        $cache->deleteItem('k');
        $cache->clear();
        $main->end();

        $spans = $this->spans();
        $this->assertSame(['app', 'put', 'k'], $this->read($spans['put app'][0], ['cache.pool', 'cache.operation.name', 'cache.key']));
        $this->assertSame('delete', $spans['delete app'][0]->getAttributes()->get('cache.operation.name'));
        $this->assertSame('clear', $spans['clear app'][0]->getAttributes()->get('cache.operation.name'));
    }

    public function testSeveralKeysAreCountedWhenTheItemsAreRead(): void
    {
        $cache = $this->adapter();
        $main = $this->mainSpan('request');
        $item = $cache->getItem('a');
        $cache->save($item->set(1));

        foreach ($cache->getItems(['a', 'b', 'c']) as $_) {
        }
        $main->end();

        $span = $this->spans()['get app'][1];
        $this->assertSame([3, 1, 2], $this->read($span, ['cache.key.count', 'cache.hit.count', 'cache.miss.count']));
    }

    public function testATagAwarePoolInvalidatesTags(): void
    {
        $cache = new TracingTagAwareAdapter(new TagAwareAdapter(new ArrayAdapter()), 'tags', $this->provider, new CacheTally($this->mainSpanContext));
        $main = $this->mainSpan('request');

        $cache->invalidateTags(['t']);
        $main->end();

        $this->assertSame('invalidate_tags', $this->spans()['invalidate_tags tags'][0]->getAttributes()->get('cache.operation.name'));
    }

    public function testNothingIsRecordedWhenTheTraceIsNotRecording(): void
    {
        $cache = $this->adapter();
        // no main span: the null span does not record

        $this->assertSame('v', $cache->get('k', static fn (): string => 'v'));

        $this->assertSame([], $this->exporter->getSpans());
    }

    private function adapter(int $minDurationMs = 0, bool $missesAreSpans = false): TracingAdapter
    {
        return new TracingAdapter(new ArrayAdapter(), 'app', $this->provider, new CacheTally($this->mainSpanContext, $minDurationMs, $missesAreSpans));
    }

    private function mainSpan(string $name): SpanInterface
    {
        $span = $this->provider->getTracer('test')->spanBuilder($name)->startSpan();
        $this->mainSpanContext->setMainSpan($span);

        return $span;
    }

    /**
     * @param list<string> $keys
     *
     * @return list<mixed>
     */
    private function read(ImmutableSpan $span, array $keys): array
    {
        return array_map(static fn (string $key): mixed => $span->getAttributes()->get($key), $keys);
    }

    /**
     * @return array<string, list<ImmutableSpan>>
     */
    private function spans(): array
    {
        $byName = [];
        foreach ($this->exporter->getSpans() as $span) {
            \assert($span instanceof ImmutableSpan);
            $byName[$span->getName()][] = $span;
        }

        return $byName;
    }

    public function testItemsNobodyReadAreStillCountedAndNothingStaysPending(): void
    {
        $cache = $this->adapter();
        $main = $this->mainSpan('request');

        $cache->getItems(['a', 'b']); // the result is dropped, unread
        $main->end();

        $this->assertSame(2, $this->spans()['request'][0]->getAttributes()->get('cache.misses'));
        $this->assertCount(1, $this->spans()['get app']);
    }

    public function testASubNamespaceInvalidatesItsOwnTags(): void
    {
        $inner = new TagAwareAdapter(new ArrayAdapter());
        $cache = new TracingTagAwareAdapter($inner, 'tags', $this->provider, new CacheTally($this->mainSpanContext));
        $main = $this->mainSpan('request');
        $namespaced = $cache->withSubNamespace('x');
        $namespaced->save($namespaced->getItem('k')->set('v')->tag('t'));

        $namespaced->invalidateTags(['t']);
        $main->end();

        $this->assertFalse($namespaced->getItem('k')->isHit(), 'its own item is gone');
        $this->assertSame('x:k', $this->spans()['put tags'][0]->getAttributes()->get('cache.key'));
    }

    public function testAThrowingCallbackIsAFailedSpan(): void
    {
        $cache = $this->adapter();
        $main = $this->mainSpan('request');

        try {
            $cache->get('k', static fn (): never => throw new \RuntimeException('boom'));
            $this->fail('the exception is the callback\'s');
        } catch (\RuntimeException) {
        }
        $main->end();

        $this->assertSame('Error', $this->spans()['get app'][0]->getStatus()->getCode());
    }

    public function testNothingIsRecordedWhileInactive(): void
    {
        $cache = new TracingAdapter(new ArrayAdapter(), 'app', $this->provider, new CacheTally($this->mainSpanContext, 0, true, false));
        $main = $this->mainSpan('request');

        $cache->get('k', static fn (): string => 'v');
        $main->end();

        $this->assertArrayNotHasKey('get app', $this->spans());
        $this->assertNull($this->spans()['request'][0]->getAttributes()->get('cache.operations.count'));
    }

    public function testByDefaultOnlyTheSlowOperationsAreSpansAMissIsOnlyCounted(): void
    {
        $cache = $this->adapter(minDurationMs: 50);
        $main = $this->mainSpan('request');

        $cache->get('k', static fn (): string => 'v'); // a fast miss
        $cache->get('k', static fn (): string => 'v'); // a fast hit
        $cache->get('slow', static function (): string {
            usleep(60_000);

            return 'v';
        }); // a miss that computes: slow enough to be a span
        $main->end();

        $spans = $this->spans();
        $this->assertCount(1, $spans['get app'], 'only the slow one');
        $this->assertSame('slow', $spans['get app'][0]->getAttributes()->get('cache.key'));
        $request = $spans['request'][0]->getAttributes();
        $this->assertSame(3, $request->get('cache.operations.count'));
        $this->assertSame(2, $request->get('cache.misses'));
    }
}
