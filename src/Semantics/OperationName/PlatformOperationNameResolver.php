<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Semantics\OperationName;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Model;

/**
 * The GenAI operation (`gen_ai.operation.name`) of a call: the one the caller names (`extra.operation_name`), else what the model does,
 * from its capabilities: `embeddings` for an embedding model, `generate_content` for one that makes an image, audio or video, `chat` for
 * the others.
 */
class PlatformOperationNameResolver implements PlatformOperationNameResolverInterface
{
    public function getOperationName(string $model, array $options, Model|null $modelInstance = null): string
    {
        $operationName = $options['extra']['operation_name'] ?? null;
        if (\is_string($operationName) && '' !== $operationName) {
            return $operationName;
        }

        $capabilities = $modelInstance?->getCapabilities() ?? [];
        // A catalog that does not know the model (the fallback one) says it can do everything: that is not what it does.
        if (\count(array_unique($capabilities, \SORT_REGULAR)) >= \count(Capability::cases())) {
            return 'chat';
        }
        if (\in_array(Capability::EMBEDDINGS, $capabilities, true) && !\in_array(Capability::OUTPUT_TEXT, $capabilities, true)) {
            return 'embeddings';
        }
        if ([] !== array_filter($capabilities, static fn (Capability $c): bool => \in_array($c, [Capability::OUTPUT_IMAGE, Capability::OUTPUT_AUDIO, Capability::TEXT_TO_IMAGE, Capability::TEXT_TO_SPEECH], true)) && !\in_array(Capability::OUTPUT_TEXT, $capabilities, true)) {
            return 'generate_content';
        }

        return 'chat';
    }
}
