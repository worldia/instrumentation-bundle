<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\AI\Platform;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\ResultConverterInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;

final class TracingResultConverter implements ResultConverterInterface
{
    public function __construct(
        private readonly ResultConverterInterface $inner,
        private readonly SpanInterface $span,
        private readonly ContentRecorder|null $content = null,
    ) {
    }

    public function supports(Model $model): bool
    {
        return $this->inner->supports($model);
    }

    public function convert(RawResultInterface $result, array $options = []): ResultInterface
    {
        try {
            $converted = $this->inner->convert($result, $options);
        } catch (\Throwable $e) {
            $this->span->recordException($e);
            $this->span->setStatus(StatusCode::STATUS_ERROR);
            $this->span->end();
            throw $e;
        }

        $this->recordResult($converted);
        $this->span->setStatus(StatusCode::STATUS_OK);

        return $converted;
        // On success, span is ended by TracingTokenUsageExtractor after token extraction.
    }

    private function recordResult(ResultInterface $result): void
    {
        try {
            $reasons = ContentRecorder::finishReasons($result);
            if ([] !== $reasons) {
                $this->span->setAttribute('gen_ai.response.finish_reasons', $reasons);
            }
            if (null !== $this->content) {
                foreach ($this->content->output($result) as $attribute => $value) {
                    $this->span->setAttribute($attribute, $value);
                }
            }
        } catch (\Throwable) {
            // the answer left out of its span, never an error of the call
        }
    }

    public function getTokenUsageExtractor(): TokenUsageExtractorInterface
    {
        return new TracingTokenUsageExtractor($this->inner->getTokenUsageExtractor(), $this->span);
    }

    /**
     * Backstop: if the deferred result is never consumed (so neither convert()
     * nor the token usage extractor runs), end the span here so it is not leaked.
     * Span::end() is idempotent, so this is a no-op on the normal path. Mirrors
     * the destructor in the HttpClient TracedResponse.
     */
    public function __destruct()
    {
        $this->span->end();
    }
}
