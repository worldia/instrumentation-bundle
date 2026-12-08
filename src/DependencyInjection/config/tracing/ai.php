<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

use Instrumentation\OnDemand\OnDemandTrigger;
use Instrumentation\Tracing\AI\Agent\Legacy\TracingAgent as LegacyTracingAgent;
use Instrumentation\Tracing\AI\Agent\TracingAgent;
use Instrumentation\Tracing\AI\GenAiSpans;
use Instrumentation\Tracing\AI\Platform\ContentRecorder;
use Instrumentation\Tracing\AI\Platform\TracingPlatform;
use Instrumentation\Tracing\AI\Toolbox\TracingToolbox;
use Instrumentation\Tracing\Bridge\MainSpanContextInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->set(ContentRecorder::class)
        ->args([
            param('tracing.ai.content.capture'),
            param('tracing.ai.content.max_length'),
            service(OnDemandTrigger::class)->nullOnInvalid(),
            param('tracing.ai.content.exclude'),
            service(MainSpanContextInterface::class)->nullOnInvalid(),
            param('tracing.ai.content.filters'),
        ])
        // The agent and tool spans for code that runs an agent loop itself.
        ->set(GenAiSpans::class)
        ->args([service(TracerProviderInterface::class), service(ContentRecorder::class)->nullOnInvalid()])
        ->public()
        ->set(TracingPlatform::class)
        ->abstract()
        // Explicit class: the container must never load the decorator that does not match the
        // installed symfony/ai-agent (its signature would fail at class load).
        ->set(TracingAgent::class, class_exists(Execution::class) ? TracingAgent::class : LegacyTracingAgent::class)
        ->abstract()
        ->set(TracingToolbox::class)
        ->abstract();
};
