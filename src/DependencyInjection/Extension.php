<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\DependencyInjection;

use Instrumentation\DependencyInjection\CompilerPass\AIAgentTracingCompilerPass;
use Instrumentation\DependencyInjection\CompilerPass\AIPlatformMetricsCompilerPass;
use Instrumentation\DependencyInjection\CompilerPass\AIPlatformTracingCompilerPass;
use Instrumentation\DependencyInjection\CompilerPass\DoctrineTracingCompilerPass;
use Instrumentation\Metrics\AI\Platform\MeteringPlatform;
use Instrumentation\Profiling\Label\ProfileLabelProviderInterface;
use Instrumentation\Semantics\Url\UrlSanitizer;
use Instrumentation\Tracing\AI\Agent\TracingAgent;
use Instrumentation\Tracing\AI\Platform\TracingPlatform;
use Instrumentation\Tracing\Bridge\MainSpanContextInterface;
use Instrumentation\Tracing\Bridge\TraceUrlGenerator;
use Instrumentation\Tracing\Bridge\TraceUrlGeneratorInterface;
use Instrumentation\Tracing\Request\EventListener\AddUserEventSubscriber;
use OpenTelemetry\SDK\Trace\SpanLimitsBuilder;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension as BaseExtension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

class Extension extends BaseExtension implements CompilerPassInterface, PrependExtensionInterface
{
    public function getAlias(): string
    {
        return 'instrumentation';
    }

    /**
     * @param array<mixed> $configs
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $container->setParameter('instrumentation.default_service_name', 'app');
        $container->setParameter('service.name', $config['resource']['service.name']);

        $this->loadSemConv($config['resource'], $container);
        $this->loadOnDemand($config, $container);

        if ($this->isConfigEnabled($container, $config['logging'])) {
            $this->loadLogging($config['logging'], $container);
        }
        if ($this->isConfigEnabled($container, $config['baggage'])) {
            $this->loadBaggage($config['baggage'], $container);
        }
        if ($this->isConfigEnabled($container, $config['tracing'])) {
            $this->loadTracing($config['tracing'], $container);
        }
        if ($this->isConfigEnabled($container, $config['metrics'])) {
            $this->loadMetrics($config['metrics'], $container);
        }
        if ($this->isConfigEnabled($container, $config['profiling'])) {
            $this->loadProfiling($config['profiling'], $container);
        }
    }

    public function prepend(ContainerBuilder $container): void
    {
        if ($container->hasExtension('twig')) {
            $container->prependExtensionConfig('twig', [
                'paths' => [
                    __DIR__.'/../Tracing/Bridge/Twig/Templates' => 'Twig',
                    __DIR__.'/../Tracing/Bridge/Profiler/Templates' => 'Instrumentation',
                ],
            ]);
        }
    }

    public function process(ContainerBuilder $container): void
    {
        (new DoctrineTracingCompilerPass())->process($container);

        if ($container->hasDefinition(TracingPlatform::class)) {
            (new AIPlatformTracingCompilerPass())->process($container);
        }

        if ($container->hasDefinition(TracingAgent::class)) {
            (new AIAgentTracingCompilerPass())->process($container);
        }

        if ($container->hasDefinition(MeteringPlatform::class)) {
            (new AIPlatformMetricsCompilerPass())->process($container);
        }
    }

    /**
     * @param array<mixed> $config
     */
    protected function loadSemConv(array $config, ContainerBuilder $container): void
    {
        $loader = $this->getLoader('semconv', $container);

        $loader->load('semconv.php');

        $container->setParameter('app.resource_info', $config);

        $container->setParameter('tracing.request.attributes.server_name', null);
        $container->setParameter('tracing.request.attributes.request_headers', []);
        $container->setParameter('tracing.http.attributes.request_headers', []);
        $container->setParameter('tracing.redacted_query_parameters', UrlSanitizer::DEFAULT_QUERY_PARAMETERS);
    }

    /**
     * @param array<mixed> $config
     */
    protected function loadBaggage(array $config, ContainerBuilder $container): void
    {
        $loader = $this->getLoader('baggage', $container);

        $loader->load('http.php');
        $loader->load('request.php');
        $loader->load('message.php');
    }

    /**
     * @param array<mixed> $config
     */
    protected function loadTracing(array $config, ContainerBuilder $container): void
    {
        $loader = $this->getLoader('tracing', $container);

        $container->setParameter('tracing.request.attributes.server_name', $config['request']['attributes']['server_name']);
        $container->setParameter('tracing.request.attributes.request_headers', array_map(static fn (string $value): string => strtolower($value), $config['request']['attributes']['request_headers']));
        $container->setParameter('tracing.request.flush_spans_after_terminate', $config['request']['flush_spans_after_terminate']);
        $container->setParameter('tracing.message.flush_spans_after_handling', $config['message']['flush_spans_after_handling']);
        $container->setParameter('tracing.http.propagate_by_default', $config['http']['propagate_by_default']);
        $container->setParameter('tracing.http.attributes.request_headers', array_map(static fn (string $value): string => strtolower($value), $config['http']['attributes']['request_headers']));
        $container->setParameter('tracing.redacted_query_parameters', array_values(array_unique([...UrlSanitizer::DEFAULT_QUERY_PARAMETERS, ...$config['redacted_query_parameters']])));

        $loader->load('tracing.php');
        $loader->load('http.php');

        if (isset($config['trace_url'])) {
            $container->register(TraceUrlGeneratorInterface::class)
                ->setClass(TraceUrlGenerator::class)->setArguments([
                    $config['trace_url'],
                ]);
        }

        $config['doctrine']['enabled'] = $config['doctrine']['instrumentation'] || $config['doctrine']['propagation'];

        foreach (['request', 'command', 'message', 'ai', 'doctrine', 'cache'] as $feature) {
            if (!$this->isConfigEnabled($container, $config[$feature])) {
                continue;
            }

            $loader->load($feature.'.php');

            foreach (['blacklist', 'methods'] as $property) {
                if (isset($config[$feature][$property])) {
                    $container->setParameter(\sprintf('tracing.%s.%s', $feature, $property), $config[$feature][$property]);
                }
            }
        }

        $container->setParameter('tracing.ai.platform.blacklist', $config['ai']['platform']['blacklist']);
        $container->setParameter('tracing.ai.content.capture', $config['ai']['content']['capture']);
        $container->setParameter('tracing.ai.content.exclude', $config['ai']['content']['exclude']);
        $container->setParameter('tracing.ai.content.filters', [
            MainSpanContextInterface::KIND_REQUEST => $config['ai']['content']['request'],
            MainSpanContextInterface::KIND_COMMAND => $config['ai']['content']['command'],
            MainSpanContextInterface::KIND_MESSAGE => $config['ai']['content']['message'],
        ]);
        $container->setParameter('tracing.ai.content.max_length', $config['ai']['content']['max_length']);
        $container->setParameter('tracing.ai.agent.blacklist', $config['ai']['agent']['blacklist']);
        $container->setParameter('tracing.ai.tool.blacklist', $config['ai']['tool']['blacklist']);

        if ($this->isConfigEnabled($container, $config['cache'])) {
            $container->setParameter('tracing.cache.active', $config['cache']['active']);
            $container->setParameter('tracing.cache.pools', $config['cache']['pools']);
            $container->setParameter('tracing.cache.exclude', $config['cache']['exclude']);
            $container->setParameter('tracing.cache.min_duration_ms', $config['cache']['min_duration_ms']);
            $container->setParameter('tracing.cache.misses_are_spans', $config['cache']['misses_are_spans']);
        }

        $container->setParameter('tracing.doctrine.connections', $config['doctrine']['connections']);
        $container->setParameter('tracing.doctrine.log_queries', $config['doctrine']['log_queries']);
        $container->setParameter('tracing.doctrine.min_duration_ms', $config['doctrine']['min_duration_ms']);
        $container->setParameter('tracing.doctrine.propagation', $config['doctrine']['propagation']);
        $container->setParameter('tracing.doctrine.statements.on_demand', $config['doctrine']['statements']['on_demand']);
        $container->setParameter('tracing.doctrine.statements.max', $config['doctrine']['statements']['max']);
        $container->setParameter('tracing.doctrine.instrumentation', $config['doctrine']['instrumentation']);

        if (!$config['request']['attributes']['user']) {
            $container->removeDefinition(AddUserEventSubscriber::class);
        } elseif (method_exists(SpanLimitsBuilder::class, 'retainGeneralIdentityAttributes')) {
            $container->getDefinition(SpanLimitsBuilder::class)->addMethodCall('retainGeneralIdentityAttributes');
        }
    }

    /**
     * @param array<mixed> $config
     */
    protected function loadLogging(array $config, ContainerBuilder $container): void
    {
        if (!class_exists(MonologBundle::class)) {
            throw new \InvalidArgumentException('Logging requires "symfony/monolog-bundle". Did you forget to add it?');
        }

        $loader = $this->getLoader('logging', $container);

        $loader->load('logging.php');

        if ($config['flush_after_request']) {
            $loader->load('request.php');
        }
    }

    /**
     * The request asked for: the token and the header of `on_demand`, or those of `profiling.on_demand` (where they were first).
     *
     * @param array<mixed> $config the whole configuration
     */
    protected function loadOnDemand(array $config, ContainerBuilder $container): void
    {
        $own = '' !== $config['on_demand']['token'];
        $container->setParameter('on_demand.token', $own ? $config['on_demand']['token'] : $config['profiling']['on_demand']['token']);
        $container->setParameter('on_demand.header', $own ? $config['on_demand']['header'] : $config['profiling']['on_demand']['header']);

        $this->getLoader('on_demand', $container)->load('on_demand.php');
    }

    /**
     * @param array<mixed> $config
     */
    protected function loadProfiling(array $config, ContainerBuilder $container): void
    {
        $container->registerForAutoconfiguration(ProfileLabelProviderInterface::class)->addTag('instrumentation.profiling.label_provider');

        foreach (['active', 'frequency', 'request_rate', 'clock', 'max_depth', 'span_attribute'] as $key) {
            $container->setParameter('profiling.'.$key, $config[$key]);
        }
        $container->setParameter('profiling.on_demand.token', $config['on_demand']['token']);
        $container->setParameter('profiling.on_demand.header', $config['on_demand']['header']);
        foreach (['url', 'application', 'environment', 'upload_deadline_ms', 'max_in_flight'] as $key) {
            $container->setParameter('profiling.pyroscope.'.$key, $config['pyroscope'][$key]);
        }

        $this->getLoader('profiling', $container)->load('profiling.php');
    }

    /**
     * @param array<mixed> $config
     */
    protected function loadMetrics(array $config, ContainerBuilder $container): void
    {
        $loader = $this->getLoader('metrics', $container);

        $loader->load('metrics.php');

        if ($this->isConfigEnabled($container, $config['message'])) {
            $loader->load('message.php');
        }
        if ($this->isConfigEnabled($container, $config['request'])) {
            $container->setParameter('metrics.request.blacklist', $config['request']['blacklist']);
            $container->setParameter('metrics.request.flush_interval', $config['request']['flush_interval']);
            $loader->load('request.php');
        }
        if ($this->isConfigEnabled($container, $config['ai'])) {
            $loader->load('ai.php');
        }
    }

    private function getLoader(string $component, ContainerBuilder $container): PhpFileLoader
    {
        $env = $container->getParameter('kernel.environment');

        if (!\is_string($env)) {
            $env = null;
        }

        return new PhpFileLoader($container, new FileLocator(__DIR__.'/config/'.$component), $env);
    }
}
