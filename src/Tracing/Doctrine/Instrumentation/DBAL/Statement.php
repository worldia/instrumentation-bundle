<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\Doctrine\Instrumentation\DBAL;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement as DoctrineStatement;
use Instrumentation\Tracing\TracerAwareTrait;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\ContextInterface;

class Statement extends AbstractStatementMiddleware
{
    use TracerAwareTrait;

    /** @var array<string,string>|null */
    private array|null $spanAttributes = null;

    /**
     * @param array<string,string>                          $attributes
     * @param ContextInterface|\Closure(): ContextInterface $parentContext the context the execute span hangs under, or what
     *                                                                     gives it when the statement runs (the connection's
     *                                                                     current `db.orm` span)
     */
    public function __construct(TracerProviderInterface $tracerProvider, private ContextInterface|\Closure $parentContext, DoctrineStatement $decoratedStatement, private string $sqlQuery, private array $attributes, private bool $logSql, private QueryTally|null $tally = null)
    {
        parent::__construct($decoratedStatement);

        $this->tracerProvider = $tracerProvider;
    }

    /**
     * The optional $params argument keeps backward compatibility with
     * doctrine/dbal 3, where Statement::execute() still accepts parameters.
     * It is forwarded as-is so that dbal 4 (which takes no argument) is never
     * passed one.
     *
     * @param array<int|string,mixed>|null $params
     */
    public function execute($params = null): Result
    {
        if (true === $this->tally?->bounded()) {
            return $this->executeBounded(...\func_get_args());
        }

        $capturing = true === $this->tally?->capturing();
        $startedAt = $capturing ? hrtime(true) : 0;
        $span = $this->getTracer()
            ->spanBuilder(StatementAttributes::spanName($this->spanAttributes(), $this->attributes))
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setParent($this->parentContext())
            ->setAttributes($this->spanAttributes())
            ->startSpan();

        if ($this->logSql) {
            $span->addEvent($this->sqlQuery);
        }

        try {
            return parent::execute(...\func_get_args());
        } finally {
            $span->end();
            if ($capturing) {
                $this->tally->captureStatement($this->sqlQuery, $this->attributes, hrtime(true) - $startedAt, true);
            }
        }
    }

    /**
     * With a minimum duration: counted on the main span, a span only when slow enough, started when the statement did.
     *
     * @param array<int|string,mixed>|null $params
     */
    private function executeBounded($params = null): Result
    {
        \assert(null !== $this->tally);
        $startedAtNs = (int) (microtime(true) * 1e9);
        $startedAt = hrtime(true);

        try {
            return parent::execute(...\func_get_args());
        } finally {
            $durationNs = hrtime(true) - $startedAt;
            $spanned = $this->tally->worthASpan($durationNs);
            $this->tally->record($durationNs, $spanned);
            if ($this->tally->capturing()) {
                $this->tally->captureStatement($this->sqlQuery, $this->attributes, $durationNs, true);
            }

            if ($spanned) {
                $span = $this->getTracer()
                    ->spanBuilder(StatementAttributes::spanName($this->spanAttributes(), $this->attributes))
                    ->setSpanKind(SpanKind::KIND_CLIENT)
                    ->setParent($this->parentContext())
                    ->setAttributes($this->spanAttributes())
                    ->setStartTimestamp($startedAtNs)
                    ->startSpan();
                if ($this->logSql) {
                    $span->addEvent($this->sqlQuery);
                }
                $span->end($startedAtNs + $durationNs);
            }
        }
    }

    /**
     * The span's attributes: the connection's and the statement's own, described once however often it runs.
     *
     * @return array<string,string>
     */
    private function spanAttributes(): array
    {
        return $this->spanAttributes ??= $this->attributes + StatementAttributes::of($this->sqlQuery, true);
    }

    private function parentContext(): ContextInterface
    {
        return $this->parentContext instanceof \Closure ? ($this->parentContext)() : $this->parentContext;
    }
}
