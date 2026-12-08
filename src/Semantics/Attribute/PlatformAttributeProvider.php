<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Semantics\Attribute;

use OpenTelemetry\SemConv\TraceAttributes;

/**
 * A GenAI call's attributes in OpenTelemetry's conventions: the operation, the provider and the request's model and parameters. The
 * platform's name in the application is a attribute of this bundle's (`ai.platform.name`): `gen_ai.system`, which it used to be put
 * in, is deprecated for `gen_ai.provider.name`.
 */
class PlatformAttributeProvider implements PlatformAttributeProviderInterface
{
    /** The options of a call that are request parameters, by the attribute they are, whatever the bridge calls them. */
    private const PARAMETERS = [
        'gen_ai.request.temperature' => ['temperature'],
        'gen_ai.request.max_tokens' => ['max_tokens', 'max_output_tokens', 'max_completion_tokens'],
        'gen_ai.request.top_p' => ['top_p'],
        'gen_ai.request.top_k' => ['top_k'],
        'gen_ai.request.frequency_penalty' => ['frequency_penalty'],
        'gen_ai.request.presence_penalty' => ['presence_penalty'],
        'gen_ai.request.seed' => ['seed'],
        'gen_ai.request.stop_sequences' => ['stop', 'stop_sequences'],
    ];

    public function getAttributes(string $platform, string $model, string $operationName, string|null $provider = null, array $options = []): array
    {
        $attributes = [
            TraceAttributes::GEN_AI_OPERATION_NAME => $operationName,
            TraceAttributes::GEN_AI_REQUEST_MODEL => $model,
            'ai.platform.name' => $platform,
        ];
        if (null !== $provider) {
            $attributes['gen_ai.provider.name'] = $provider;
        }

        foreach (self::PARAMETERS as $attribute => $names) {
            foreach ($names as $name) {
                $value = $options[$name] ?? $options['extra'][$name] ?? null;
                if ('gen_ai.request.stop_sequences' === $attribute) {
                    $value = \is_string($value) ? [$value] : (\is_array($value) ? array_values(array_filter($value, '\is_string')) : null);
                    if ([] === $value) {
                        $value = null;
                    }
                } elseif (!\is_int($value) && !\is_float($value)) {
                    $value = null;
                }
                if (null !== $value) {
                    $attributes[$attribute] = $value;
                    break;
                }
            }
        }

        return $attributes;
    }
}
