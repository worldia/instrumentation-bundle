<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Tracing;

use Instrumentation\Semantics\Attribute\ServerRequestAttributeProviderInterface;
use Instrumentation\Semantics\Attribute\ServerResponseAttributeProviderInterface;
use Instrumentation\Semantics\OperationName\CommandOperationNameResolver;
use Instrumentation\Semantics\OperationName\ServerRequestOperationNameResolverInterface;
use Instrumentation\Tracing\Bridge\MainSpanContext;
use Instrumentation\Tracing\Bridge\MainSpanContextInterface;
use Instrumentation\Tracing\Command\EventListener\CommandEventSubscriber;
use Instrumentation\Tracing\Request\EventListener\RequestEventSubscriber;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** What `tracing.ai.content.<kind>` matches: the subject of the operation being handled, as the sampling blacklists of the kind see it. */
final class ContentFilterSubjectTest extends TestCase
{
    private function command(MainSpanContext $main, Command $command): void
    {
        $subscriber = new CommandEventSubscriber(new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter())), $main, new CommandOperationNameResolver());
        $input = new ArrayInput([]);
        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, new NullOutput()));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, new NullOutput(), 0)); // ends the span and its scope
    }

    public function testACommandIsKnownByItsName(): void
    {
        $main = new MainSpanContext();

        $this->command($main, new Command('app:reference:enrich'));

        $this->assertSame(MainSpanContextInterface::KIND_COMMAND, $main->getOperationKind());
        $this->assertSame('app:reference:enrich', $main->getOperationSubject());
    }

    public function testACommandWithNoNameIsTheUnknownCommandOfTheSamplingVoter(): void
    {
        $main = new MainSpanContext();

        $this->command($main, new Command());

        $this->assertSame('unknown-command', $main->getOperationSubject());
    }

    private function request(MainSpanContext $main, Request $request, int $type): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $subscriber = new RequestEventSubscriber(
            new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter())),
            $main,
            $this->createStub(ServerRequestOperationNameResolverInterface::class),
            $this->createStub(ServerRequestAttributeProviderInterface::class),
            $this->createStub(ServerResponseAttributeProviderInterface::class),
            false,
        );

        $subscriber->onRequestEvent(new RequestEvent($kernel, $request, $type));
        $subscriber->onFinishRequestEvent(new FinishRequestEvent($kernel, $request, $type));
        if (HttpKernelInterface::MAIN_REQUEST === $type) {
            $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));
        }
    }

    public function testAMainRequestIsKnownByItsPathFromItsStart(): void
    {
        $main = new MainSpanContext();

        $this->request($main, Request::create('/api/trips?x=1'), HttpKernelInterface::MAIN_REQUEST);

        $this->assertSame(MainSpanContextInterface::KIND_REQUEST, $main->getOperationKind());
        $this->assertSame('/api/trips', $main->getOperationSubject(), 'the path info, as tracing.request.blacklist matches it, routed or not');
    }

    public function testASubRequestDoesNotReplaceWhatTheMainRequestIs(): void
    {
        $main = new MainSpanContext();
        $main->setOperationSubject(MainSpanContextInterface::KIND_REQUEST, '/api/trips');

        $this->request($main, Request::create('/_fragment/widget'), HttpKernelInterface::SUB_REQUEST);

        $this->assertSame('/api/trips', $main->getOperationSubject());
    }
}
