<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

use Instrumentation\Semantics\Attribute\AgentAttributeProvider;
use Instrumentation\Semantics\Attribute\AgentAttributeProviderInterface;
use Instrumentation\Semantics\Attribute\ClientRequestAttributeProvider;
use Instrumentation\Semantics\Attribute\ClientRequestAttributeProviderInterface;
use Instrumentation\Semantics\Attribute\DoctrineConnectionAttributeProvider;
use Instrumentation\Semantics\Attribute\DoctrineConnectionAttributeProviderInterface;
use Instrumentation\Semantics\Attribute\MessageAttributeProvider;
use Instrumentation\Semantics\Attribute\MessageAttributeProviderInterface;
use Instrumentation\Semantics\Attribute\PlatformAttributeProvider;
use Instrumentation\Semantics\Attribute\PlatformAttributeProviderInterface;
use Instrumentation\Semantics\Attribute\ServerRequestAttributeProvider;
use Instrumentation\Semantics\Attribute\ServerRequestAttributeProviderInterface;
use Instrumentation\Semantics\Attribute\ServerResponseAttributeProvider;
use Instrumentation\Semantics\Attribute\ServerResponseAttributeProviderInterface;
use Instrumentation\Semantics\Attribute\ToolAttributeProvider;
use Instrumentation\Semantics\Attribute\ToolAttributeProviderInterface;
use Instrumentation\Semantics\OperationName\AgentOperationNameResolver;
use Instrumentation\Semantics\OperationName\AgentOperationNameResolverInterface;
use Instrumentation\Semantics\OperationName\ClientRequestOperationNameResolver;
use Instrumentation\Semantics\OperationName\ClientRequestOperationNameResolverInterface;
use Instrumentation\Semantics\OperationName\CommandOperationNameResolver;
use Instrumentation\Semantics\OperationName\CommandOperationNameResolverInterface;
use Instrumentation\Semantics\OperationName\MessageOperationNameResolver;
use Instrumentation\Semantics\OperationName\MessageOperationNameResolverInterface;
use Instrumentation\Semantics\OperationName\PlatformOperationNameResolver;
use Instrumentation\Semantics\OperationName\PlatformOperationNameResolverInterface;
use Instrumentation\Semantics\OperationName\RoutePath\RouteCacheWarmer;
use Instrumentation\Semantics\OperationName\RoutePath\RoutePathResolver;
use Instrumentation\Semantics\OperationName\RoutePath\RoutePathResolverInterface;
use Instrumentation\Semantics\OperationName\RoutePathServerRequestOperationNameResolver;
use Instrumentation\Semantics\OperationName\ServerRequestOperationNameResolverInterface;
use Instrumentation\Semantics\OperationName\ToolOperationNameResolver;
use Instrumentation\Semantics\OperationName\ToolOperationNameResolverInterface;
use Instrumentation\Semantics\ResourceInfoProvider;
use Instrumentation\Semantics\ResourceInfoProviderInterface;
use Instrumentation\Semantics\Url\UrlSanitizer;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Routing\RouterInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->set(ResourceInfoProviderInterface::class, ResourceInfoProvider::class)
        ->args([
            param('app.resource_info'),
        ])

        ->set(ResourceInfo::class)
        ->factory([service(ResourceInfoProviderInterface::class), 'getInfo'])

        ->set(UrlSanitizer::class)
        ->args([
            param('tracing.redacted_query_parameters'),
        ])

        ->set(ServerRequestAttributeProviderInterface::class, ServerRequestAttributeProvider::class)
        ->args([
            param('tracing.request.attributes.server_name'),
            param('tracing.request.attributes.request_headers'),
            service(UrlSanitizer::class),
            service(RoutePathResolverInterface::class),
        ])
        ->set(ServerResponseAttributeProviderInterface::class, ServerResponseAttributeProvider::class)
        ->set(MessageAttributeProviderInterface::class, MessageAttributeProvider::class)
        ->set(ClientRequestAttributeProviderInterface::class, ClientRequestAttributeProvider::class)
        ->args([
            param('tracing.http.attributes.request_headers'),
            service(UrlSanitizer::class),
        ])
        ->set(DoctrineConnectionAttributeProviderInterface::class, DoctrineConnectionAttributeProvider::class)
        ->set(PlatformAttributeProviderInterface::class, PlatformAttributeProvider::class)
        ->set(AgentAttributeProviderInterface::class, AgentAttributeProvider::class)
        ->set(ToolAttributeProviderInterface::class, ToolAttributeProvider::class)

        ->set(ClientRequestOperationNameResolverInterface::class, ClientRequestOperationNameResolver::class)
        ->set(MessageOperationNameResolverInterface::class, MessageOperationNameResolver::class)
        ->set(CommandOperationNameResolverInterface::class, CommandOperationNameResolver::class)
        ->set(PlatformOperationNameResolverInterface::class, PlatformOperationNameResolver::class)
        ->set(AgentOperationNameResolverInterface::class, AgentOperationNameResolver::class)
        ->set(ToolOperationNameResolverInterface::class, ToolOperationNameResolver::class)
        ->set(ServerRequestOperationNameResolverInterface::class, RoutePathServerRequestOperationNameResolver::class)
        ->args([
            service(RoutePathResolverInterface::class),
        ])

        ->set(RouteCacheWarmer::class)
        ->args([
            service(RouterInterface::class),
        ])
        ->autoconfigure()

        ->set(RoutePathResolverInterface::class, RoutePathResolver::class)
        ->args([
            service(RouteCacheWarmer::class),
            param('kernel.cache_dir'),
        ])
        ->autoconfigure()
    ;
};
