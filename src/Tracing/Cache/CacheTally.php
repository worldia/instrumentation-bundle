<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\Cache;

use Instrumentation\Tracing\Bridge\MainSpanContextInterface;

/**
 * What a request, command or message asked of its caches, counted on its main span (`cache.operations.count`, `cache.hits`,
 * `cache.misses`, `cache.operations.spans`), and which operations are spans of their own: a request runs hundreds of them, so a span
 * per operation is unbounded (see the Doctrine tally). An operation at least as slow as the minimum is a span (a miss that computes something is), as is any miss when asked;
 * the others are only counted.
 *
 * One tally serves every pool of the container; it follows the main span, so a pool that outlives a request in a long-lived worker
 * starts a new count for the next one.
 */
final class CacheTally
{
    private string|null $mainSpanId = null;
    private int $count = 0;
    private int $hits = 0;
    private int $misses = 0;
    private int $spans = 0;

    private readonly int $minDurationNs;

    public function __construct(
        private readonly MainSpanContextInterface $mainSpanContext,
        int $minDurationMs = 0,
        private readonly bool $missesAreSpans = false,
        private readonly bool $active = true,
    ) {
        $this->minDurationNs = max(0, $minDurationMs) * 1_000_000;
    }

    /** Whether the main span records, and tracing is active: an operation of an unsampled trace is neither timed nor counted. */
    public function recording(): bool
    {
        return $this->active && $this->mainSpanContext->getMainSpan()->isRecording();
    }

    /** Whether an operation that took this long, and missed or not, is a span of its own. */
    public function worthASpan(int $durationNs, int $misses): bool
    {
        return $durationNs >= $this->minDurationNs || ($this->missesAreSpans && $misses > 0);
    }

    /** Count an operation on the main span; `$spanned` says it became a span of its own. */
    public function record(int $hits, int $misses, bool $spanned): void
    {
        $main = $this->mainSpanContext->getMainSpan();
        $id = $main->getContext()->getSpanId();
        if ($id !== $this->mainSpanId) {
            $this->mainSpanId = $id;
            $this->count = $this->hits = $this->misses = $this->spans = 0;
        }

        ++$this->count;
        $this->hits += $hits;
        $this->misses += $misses;
        if ($spanned) {
            ++$this->spans;
        }

        if ($main->isRecording()) {
            $main->setAttributes([
                'cache.operations.count' => $this->count,
                'cache.hits' => $this->hits,
                'cache.misses' => $this->misses,
                'cache.operations.spans' => $this->spans,
            ]);
        }
    }
}
