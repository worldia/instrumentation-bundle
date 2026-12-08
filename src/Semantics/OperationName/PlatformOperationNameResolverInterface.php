<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Semantics\OperationName;

use Symfony\AI\Platform\Model;

interface PlatformOperationNameResolverInterface
{
    /**
     * @param array<string,mixed> $options
     *
     * @return string&non-empty-string
     */
    public function getOperationName(string $model, array $options, Model|null $modelInstance = null): string;
}
