<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Semantics\Attribute;

interface PlatformAttributeProviderInterface
{
    /**
     * @param string               $platform the platform's name in the application (the `ai.platform` tag's name)
     * @param string|null          $provider the GenAI provider (`gen_ai.provider.name`), when it is known
     * @param array<string, mixed> $options  the options of the call, whose request parameters are attributes
     *
     * @return array<non-empty-string,string|int|float|list<string>>
     */
    public function getAttributes(string $platform, string $model, string $operationName, string|null $provider = null, array $options = []): array;
}
