<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\AI\Platform;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\SemConv\TraceAttributes;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageExtractorInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

final class TracingTokenUsageExtractor implements TokenUsageExtractorInterface
{
    public function __construct(
        private readonly TokenUsageExtractorInterface|null $inner,
        private readonly SpanInterface $span,
    ) {
    }

    public function extract(RawResultInterface $rawResult, array $options = []): TokenUsageInterface|null
    {
        try {
            if (null === $this->inner) {
                return null;
            }

            $tokenUsage = $this->inner->extract($rawResult, $options);

            if (null === $tokenUsage) {
                return null;
            }

            $input = InputTokens::of($tokenUsage);
            if (null !== $input) {
                $this->span->setAttribute(TraceAttributes::GEN_AI_USAGE_INPUT_TOKENS, $input);
            }
            if (null !== $tokenUsage->getCompletionTokens()) {
                $this->span->setAttribute(TraceAttributes::GEN_AI_USAGE_OUTPUT_TOKENS, $tokenUsage->getCompletionTokens());
            }
            $this->recordDetails($tokenUsage);

            return $tokenUsage;
        } finally {
            $this->span->end();
        }
    }

    /** What the provider says it answered with, and the parts of the usage the conventions name: never an error of the call (an older usage object may lack a getter). */
    private function recordDetails(TokenUsageInterface $tokenUsage): void
    {
        try {
            foreach ([
                TraceAttributes::GEN_AI_RESPONSE_MODEL => $tokenUsage->getModel(),
                'gen_ai.usage.cache_read.input_tokens' => $tokenUsage->getCacheReadTokens() ?? $tokenUsage->getCachedTokens(),
                'gen_ai.usage.cache_creation.input_tokens' => $tokenUsage->getCacheCreationTokens(),
                'gen_ai.usage.reasoning.output_tokens' => $tokenUsage->getThinkingTokens(),
            ] as $attribute => $value) {
                if (null !== $value) {
                    $this->span->setAttribute($attribute, $value);
                }
            }
        } catch (\Throwable) {
            // left out of the span
        }
    }
}
