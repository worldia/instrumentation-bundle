<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\Bridge;

use OpenTelemetry\API\Trace\SpanInterface;

interface MainSpanContextInterface
{
    public const KIND_REQUEST = 'request';
    public const KIND_COMMAND = 'command';
    public const KIND_MESSAGE = 'message';

    public function setCurrent(): void;

    public function getMainSpan(): SpanInterface;

    public function setMainSpan(SpanInterface $span): void;

    public function getOperationName(): string|null;

    public function setOperationName(string|null $name): void;

    /**
     * What the operation being handled is, as the sampling voters of its kind see it (the request's path, the command's name, the
     * message's class): what the `blacklist`s of `tracing.request`, `tracing.command` and `tracing.message` match, and so what the
     * content filters of `tracing.ai.content` match.
     */
    public function setOperationSubject(string $kind, string|null $subject): void;

    /** One of the `KIND_*` constants, null before an operation is known. */
    public function getOperationKind(): string|null;

    public function getOperationSubject(): string|null;
}
