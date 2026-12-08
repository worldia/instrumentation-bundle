<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Semantics\GenAi;

/**
 * The GenAI provider (`gen_ai.provider.name`) a model is served by, from the bridge its class lives in
 * (`Symfony\AI\Platform\Bridge\Anthropic\...` is `anthropic`): OpenTelemetry's well-known values where it has one, the bridge's name
 * in snake case otherwise.
 */
final class ProviderName
{
    private const WELL_KNOWN = [
        'Anthropic' => 'anthropic',
        'Gemini' => 'gcp.gemini',
        'VertexAi' => 'gcp.vertex_ai',
        'OpenAi' => 'openai',
        'Azure' => 'azure.ai.openai',
        'Bedrock' => 'aws.bedrock',
        'Cohere' => 'cohere',
        'DeepSeek' => 'deepseek',
        'Mistral' => 'mistral_ai',
        'Perplexity' => 'perplexity',
        'Groq' => 'groq',
        'Ollama' => 'ollama',
    ];

    public static function of(object|null $model): string|null
    {
        if (null === $model || 1 !== preg_match('~\\\\Bridge\\\\([A-Za-z0-9]+)\\\\~', $model::class, $match)) {
            return null;
        }

        return self::WELL_KNOWN[$match[1]] ?? strtolower((string) preg_replace('~(?<!^)[A-Z]~', '_$0', $match[1]));
    }
}
