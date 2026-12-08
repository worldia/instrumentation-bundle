<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\AI\Platform;

use Instrumentation\Semantics\Attribute\PlatformAttributeProviderInterface;
use Instrumentation\Semantics\GenAi\ProviderName;
use Instrumentation\Semantics\OperationName\PlatformOperationNameResolverInterface;
use Instrumentation\Tracing\AI\Sampling\OperationNameVoter;
use Instrumentation\Tracing\TracerAwareTrait;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;

final class TracingPlatform implements PlatformInterface
{
    use TracerAwareTrait;

    public function __construct(
        private readonly PlatformInterface $platform,
        TracerProviderInterface $tracerProvider,
        private readonly PlatformOperationNameResolverInterface $operationNameResolver,
        private readonly PlatformAttributeProviderInterface $attributeProvider,
        private readonly string $system,
        private readonly OperationNameVoter $voter,
        private readonly ContentRecorder|null $content = null,
    ) {
        $this->tracerProvider = $tracerProvider;
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $modelName = $model instanceof Model ? $model->getName() : $model;

        if (!$this->voter->shouldTrace($modelName)) {
            return $this->platform->invoke($model, $input, $options);
        }

        $modelInstance = $model instanceof Model ? $model : $this->findModel($modelName);
        $operationName = $this->operationNameResolver->getOperationName($modelName, $options, $modelInstance);

        // The conventions name the span after the operation and the model: `chat claude-haiku-5-5`.
        $span = $this->getTracer()
            ->spanBuilder($operationName.' '.$modelName) // @phpstan-ignore-line
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttributes($this->attributeProvider->getAttributes($this->system, $modelName, $operationName, ProviderName::of($modelInstance), $options))
            ->startSpan();

        $capturing = true === $this->content?->capturing();
        if ($capturing) {
            $this->recordInput($span, $input);
        }

        // Activate the span for the inner invocation so the platform's own work — notably the outbound
        // HTTP request to the model provider — is recorded as a child of this span rather than a sibling.
        // The model client issues that request synchronously within invoke(), so this window covers it;
        // the span itself stays open past here (ended once the deferred result is consumed) via
        // TracingResultConverter.
        $scope = $span->activate();

        try {
            $deferredResult = $this->platform->invoke($model, $input, $options);
        } catch (\Throwable $e) {
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR);
            $span->end();
            throw $e;
        } finally {
            $scope->detach();
        }

        return new DeferredResult(
            new TracingResultConverter($deferredResult->getResultConverter(), $span, $capturing ? $this->content : null),
            $deferredResult->getRawResult(),
            $options,
        );
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
    }

    private function findModel(string $name): Model|null
    {
        try {
            return '' === $name ? null : $this->platform->getModelCatalog()->getModel($name);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<mixed>|string|object $input
     */
    private function recordInput(SpanInterface $span, array|string|object $input): void
    {
        try {
            foreach ($this->content?->input($input) ?? [] as $attribute => $value) {
                $span->setAttribute($attribute, $value);
            }
        } catch (\Throwable) {
            // the content of a call left out of its span, never an error of the call
        }
    }
}
