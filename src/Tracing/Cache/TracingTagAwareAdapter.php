<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\Cache;

use OpenTelemetry\API\Trace\TracerProviderInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * {@see TracingAdapter} for a pool that has tags.
 */
class TracingTagAwareAdapter extends TracingAdapter implements TagAwareAdapterInterface, TagAwareCacheInterface
{
    public function __construct(TagAwareAdapterInterface $pool, string $poolName, TracerProviderInterface $tracerProvider, CacheTally $tally)
    {
        parent::__construct($pool, $poolName, $tracerProvider, $tally);
    }

    public function invalidateTags(array $tags): bool
    {
        if ($this->disabled?->__invoke()) {
            return $this->tagAwarePool()->invalidateTags($tags);
        }
        $event = $this->start(__FUNCTION__);
        try {
            return $event->result = $this->tagAwarePool()->invalidateTags($tags);
        } finally {
            $event->end = microtime(true);
            $this->flush();
        }
    }

    /** The pool is replaced by a namespaced one when this has a sub-namespace: always read it from the parent. */
    private function tagAwarePool(): TagAwareAdapterInterface
    {
        \assert($this->pool instanceof TagAwareAdapterInterface);

        return $this->pool;
    }
}
