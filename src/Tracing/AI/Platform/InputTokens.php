<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\AI\Platform;

use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

/**
 * The input tokens of a call, as OpenTelemetry's GenAI conventions count them: all of them, the cached ones too. A provider that reports its
 * prompt cache apart (Anthropic: the tokens read from the cache and the tokens written to it are not in its `input_tokens`) has them added;
 * one that counts them in its prompt tokens (Gemini's cached content is a part of the prompt) is left as it is.
 */
final class InputTokens
{
    public static function of(TokenUsageInterface $tokenUsage): int|null
    {
        $prompt = $tokenUsage->getPromptTokens();
        $cacheRead = $tokenUsage->getCacheReadTokens();
        $cacheWrite = $tokenUsage->getCacheCreationTokens();

        if (null === $cacheRead && null === $cacheWrite) {
            return $prompt;
        }

        return ($prompt ?? 0) + ($cacheRead ?? 0) + ($cacheWrite ?? 0);
    }
}
