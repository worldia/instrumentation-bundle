<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\Cache;

use Instrumentation\Tracing\TracerAwareTrait;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapterEvent;

/**
 * A cache pool that says what is asked of it: Symfony's recording decorator, whose calls are made spans (and counted on the main span,
 * see {@see CacheTally}) once they are done, started when the call was.
 *
 * OpenTelemetry has no convention for a cache, so the attributes are this bundle's, named as Sentry's cache view reads them:
 * `cache.pool`, `cache.operation.name` (get, has, put, delete, clear or invalidate_tags), `cache.key` (an operation on one key),
 * `cache.key.count` (on several), `cache.hit` (a get on one key) and `cache.hit.count` / `cache.miss.count` (a get on several).
 * A `get` with a callback is a miss when the callback ran, and then lasts as long as it did.
 */
class TracingAdapter extends TraceableAdapter
{
    use TracerAwareTrait;

    private const OPERATIONS = [
        'get' => 'get', 'getItem' => 'get', 'getItems' => 'get', 'hasItem' => 'has',
        'save' => 'put', 'saveDeferred' => 'put', 'commit' => 'put',
        'delete' => 'delete', 'deleteItem' => 'delete', 'deleteItems' => 'delete',
        'clear' => 'clear', 'invalidateTags' => 'invalidate_tags',
    ];

    /** @var list<TraceableAdapterEvent> the calls made, not yet spans */
    private array $pending = [];

    public function __construct(AdapterInterface $pool, private readonly string $poolName, TracerProviderInterface $tracerProvider, private readonly CacheTally $tally)
    {
        parent::__construct($pool, fn (): bool => !$this->tally->recording());
        $this->tracerProvider = $tracerProvider;
    }

    /**
     * @param array<mixed>|null $metadata
     */
    public function get(string $key, callable $callback, float|null $beta = null, array|null &$metadata = null): mixed
    {
        try {
            return parent::get($key, $callback, $beta, $metadata);
        } finally {
            $this->flush();
        }
    }

    public function getItem(mixed $key): \Symfony\Component\Cache\CacheItem
    {
        try {
            return parent::getItem($key);
        } finally {
            $this->flush();
        }
    }

    public function hasItem(mixed $key): bool
    {
        try {
            return parent::hasItem($key);
        } finally {
            $this->flush();
        }
    }

    public function deleteItem(mixed $key): bool
    {
        try {
            return parent::deleteItem($key);
        } finally {
            $this->flush();
        }
    }

    public function save(\Psr\Cache\CacheItemInterface $item): bool
    {
        try {
            return parent::save($item);
        } finally {
            $this->flush();
        }
    }

    public function saveDeferred(\Psr\Cache\CacheItemInterface $item): bool
    {
        try {
            return parent::saveDeferred($item);
        } finally {
            $this->flush();
        }
    }

    public function getItems(array $keys = []): iterable
    {
        try {
            $items = parent::getItems($keys);

            // Read now, not as the caller gets to it: the hits and misses are known as the items are read, and a result nobody iterates
            // (or iterates late) would leave its call pending for good. The pool's items come in one round trip anyway.
            return $items instanceof \Generator ? iterator_to_array($items) : $items;
        } finally {
            $this->flush();
        }
    }

    public function clear(string $prefix = ''): bool
    {
        try {
            return parent::clear($prefix);
        } finally {
            $this->flush();
        }
    }

    public function deleteItems(array $keys): bool
    {
        try {
            return parent::deleteItems($keys);
        } finally {
            $this->flush();
        }
    }

    public function commit(): bool
    {
        try {
            return parent::commit();
        } finally {
            $this->flush();
        }
    }

    public function delete(string $key): bool
    {
        try {
            return parent::delete($key);
        } finally {
            $this->flush();
        }
    }

    public function reset(): void
    {
        $this->pending = [];
        parent::reset();
    }

    public function __clone()
    {
        // A pool with a sub-namespace has its own calls: the ones pending are the original's to make spans of.
        $this->pending = [];
    }

    protected function start(string $name): TraceableAdapterEvent
    {
        return $this->pending[] = parent::start($name);
    }

    protected function flush(): void
    {
        // The recorder keeps every call for a profiler; nobody reads them here.
        $this->clearCalls();

        $still = [];
        foreach ($this->pending as $event) {
            if (!isset($event->end)) {
                $still[] = $event;
                continue;
            }
            try {
                $this->span($event);
            } catch (\Throwable) {
                // an operation left out of the trace, never an error of the cache's
            }
        }
        $this->pending = $still;
    }

    private function span(TraceableAdapterEvent $event): void
    {
        $durationNs = (int) round(($event->end - $event->start) * 1e9);
        $spanned = $this->tally->worthASpan($durationNs, $event->misses);
        $this->tally->record($event->hits, $event->misses, $spanned);
        if (!$spanned) {
            return;
        }

        $operation = self::OPERATIONS[$event->name] ?? $event->name;
        $attributes = ['cache.pool' => $this->poolName, 'cache.operation.name' => $operation];

        $result = $event->result ?? null;
        $keys = !\is_array($result) ? [] : ('deleteItems' === $event->name ? array_values((array) ($result['keys'] ?? [])) : array_keys($result));
        if (\in_array($event->name, ['get', 'getItem', 'hasItem', 'deleteItem', 'delete', 'save', 'saveDeferred'], true) && 1 === \count($keys)) {
            $attributes['cache.key'] = $event->namespace.$keys[0];
            if (\in_array($event->name, ['get', 'getItem'], true)) {
                $attributes['cache.hit'] = $event->hits > 0;
            }
        } elseif ($keys) {
            $attributes['cache.key.count'] = \count($keys);
            if ('getItems' === $event->name) {
                $attributes['cache.hit.count'] = $event->hits;
                $attributes['cache.miss.count'] = $event->misses;
            }
        }

        $startNs = (int) round($event->start * 1e9);
        $span = $this->getTracer()
            ->spanBuilder($operation.' '.$this->poolName) // @phpstan-ignore-line
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttributes($attributes)
            ->setStartTimestamp($startNs)
            ->startSpan();
        // The recorder sets a call's result once it has returned: without one, it threw (the pool, or the callback of a `get`).
        if (!isset($event->result)) {
            $span->setStatus(StatusCode::STATUS_ERROR);
        }
        $span->end($startNs + $durationNs);
    }
}
