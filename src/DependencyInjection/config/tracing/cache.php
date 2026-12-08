<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

use Instrumentation\Tracing\Bridge\MainSpanContextInterface;
use Instrumentation\Tracing\Cache\CacheTally;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->set(CacheTally::class)
        ->args([
            service(MainSpanContextInterface::class),
            param('tracing.cache.min_duration_ms'),
            param('tracing.cache.misses_are_spans'),
            param('tracing.cache.active'),
        ])
    ;
};
