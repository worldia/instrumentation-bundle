<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\Bridge;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\SDK\Trace\Span;
use Symfony\Contracts\Service\ResetInterface;

final class MainSpanContext implements MainSpanContextInterface, ResetInterface
{
    private SpanInterface|null $mainSpan = null;
    private string|null $operationName = null;
    private string|null $operationKind = null;
    private string|null $operationSubject = null;

    public function setCurrent(): void
    {
        $this->mainSpan = Span::getCurrent();
    }

    public function getMainSpan(): SpanInterface
    {
        if (!$this->mainSpan) {
            return Span::getCurrent();
        }

        return $this->mainSpan;
    }

    public function setMainSpan(SpanInterface $span): void
    {
        $this->mainSpan = $span;
    }

    public function getOperationName(): string|null
    {
        return $this->operationName;
    }

    public function setOperationName(string|null $name): void
    {
        $this->operationName = $name;
    }

    public function setOperationSubject(string $kind, string|null $subject): void
    {
        $this->operationKind = $kind;
        $this->operationSubject = $subject;
    }

    public function getOperationKind(): string|null
    {
        return $this->operationKind;
    }

    public function getOperationSubject(): string|null
    {
        return $this->operationSubject;
    }

    public function reset(): void
    {
        $this->mainSpan = null;
        $this->operationName = null;
        $this->operationKind = null;
        $this->operationSubject = null;
    }
}
