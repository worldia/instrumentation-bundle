<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\DependencyInjection\CompilerPass;

use Instrumentation\Tracing\Cache\CacheTally;
use Instrumentation\Tracing\Cache\TracingAdapter;
use Instrumentation\Tracing\Cache\TracingTagAwareAdapter;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Decorates the cache pools (the services tagged `cache.pool`: `cache.app`, `cache.system` and every pool of the application) with a
 * {@see TracingAdapter}, the ones `tracing.cache.pools` names, or every one when it names none.
 */
final class CacheTracingCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('tracing.cache.pools') || !$container->hasDefinition(CacheTally::class)) {
            return;
        }

        /** @var list<string> $only */
        $only = $container->getParameter('tracing.cache.pools');
        /** @var list<string> $excluded */
        $excluded = $container->hasParameter('tracing.cache.exclude') ? $container->getParameter('tracing.cache.exclude') : [];

        foreach ($container->findTaggedServiceIds('cache.pool') as $id => $tags) {
            $definition = $container->getDefinition($id);
            if ($definition->isAbstract()) {
                continue;
            }

            $name = $tags[0]['name'] ?? $id;
            if ([] !== $only && !\in_array($name, $only, true) && !\in_array($id, $only, true)) {
                continue;
            }
            if (\in_array($name, $excluded, true) || \in_array($id, $excluded, true)) {
                continue;
            }

            $this->decorate($container, $id, $name, $definition);
        }
    }

    /**
     * As Symfony's own recorder does (the pass cannot be a plain decoration: it runs once the pools are resolved): the pool becomes
     * the inner service of a tracing one, which takes its id, tags and visibility.
     */
    private function decorate(ContainerBuilder $container, string $id, string $name, Definition $definition): void
    {
        $class = $container->getParameterBag()->resolveValue($definition->getClass());
        $tracing = new Definition(\is_string($class) && is_subclass_of($class, TagAwareAdapterInterface::class) ? TracingTagAwareAdapter::class : TracingAdapter::class);
        $tracing->setTags($definition->getTags());
        $tracing->setPublic($definition->isPublic());
        $tracing->setArguments([
            new Reference($innerId = $id.'.tracing_inner'),
            $name,
            new Reference(TracerProviderInterface::class),
            new Reference(CacheTally::class),
        ]);

        foreach ($definition->getMethodCalls() as [$method, $args]) {
            if ('setCallbackWrapper' !== $method || !$args[0] instanceof Definition || !($args[0]->getArguments()[2] ?? null) instanceof Definition) {
                continue;
            }
            if ([new Reference($id), 'setCallbackWrapper'] == $args[0]->getArguments()[2]->getFactory()) {
                $args[0]->getArguments()[2]->setFactory([new Reference($innerId), 'setCallbackWrapper']);
            }
        }

        $definition->setTags(array_intersect_key($definition->getTags(), ['kernel.reset' => true]));
        $definition->setPublic(false);

        $container->setDefinition($innerId, $definition);
        $container->setDefinition($id, $tracing);

        $this->addToResetter($id, $innerId, $container);
    }

    /**
     * The services resetter ran before this pass: the inner pool is added to it, as the decorator only resets what it decorates.
     */
    private function addToResetter(string $id, string $innerId, ContainerBuilder $container): void
    {
        if (!$container->has('services_resetter')) {
            return;
        }

        $resetter = $container->findDefinition('services_resetter');
        $services = $resetter->getArguments()[0] ?? null;
        $methods = $resetter->getArguments()[1] ?? null;

        if (!$services instanceof IteratorArgument || !isset($methods[$id])) {
            return;
        }

        $services->setValues($services->getValues() + [$innerId => new Reference($innerId, ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE)]);
        $methods[$innerId] = $methods[$id];
        $resetter->replaceArgument(1, $methods);
    }
}
