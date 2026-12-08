<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Tracing\Messenger\EventListener;

use Instrumentation\Semantics\Attribute\MessageAttributeProvider;
use Instrumentation\Semantics\OperationName\MessageOperationNameResolver;
use Instrumentation\Tracing\Bridge\MainSpanContext;
use Instrumentation\Tracing\Messenger\EventListener\MessageEventSubscriber;
use Instrumentation\Tracing\Messenger\Stamp\TraceContextStamp;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpSender;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

class MessageEventSubscriberTest extends TestCase
{
    private InMemoryExporter $exporter;
    private MessageEventSubscriber $subscriber;
    private MainSpanContext $main;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter();
        $provider = new TracerProvider(new SimpleSpanProcessor($this->exporter));

        $this->subscriber = new MessageEventSubscriber(
            $provider,
            $this->main = new MainSpanContext(),
            new MessageOperationNameResolver(),
            new MessageAttributeProvider(),
            false,
        );
    }

    public function testASentMessageIsOneProducerSpanNamingItsTransports(): void
    {
        $event = new SendMessageToTransportsEvent(new Envelope(new \stdClass()), ['async' => new \stdClass(), 'audit' => new \stdClass()]);

        $this->subscriber->onSend($event);
        $this->subscriber->onSent($event);

        $spans = $this->exporter->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(SpanKind::KIND_PRODUCER, $spans[0]->getKind());
        $this->assertSame('message stdClass send', $spans[0]->getName());
        $this->assertSame('send', $spans[0]->getAttributes()->get('messaging.operation.name'));
        $this->assertSame('send', $spans[0]->getAttributes()->get('messaging.operation.type'));
        $this->assertSame('async', $spans[0]->getAttributes()->get('messaging.destination.name'));
        $this->assertSame(['async', 'audit'], $spans[0]->getAttributes()->get('messenger.transports'));
    }

    public function testAMessagePublishedToRabbitMqNamesItsRoutingKey(): void
    {
        if (!class_exists(AmqpStamp::class)) {
            $this->markTestSkipped('symfony/amqp-messenger is not installed');

            return;
        }

        $event = new SendMessageToTransportsEvent((new Envelope(new \stdClass()))->with(new AmqpStamp('places.searched')), ['async' => $this->createStub(AmqpSender::class)]);

        $this->subscriber->onSend($event);
        $this->subscriber->onSent($event);

        $attributes = $this->exporter->getSpans()[0]->getAttributes();
        $this->assertSame('places.searched', $attributes->get('rabbitmq.destination.routing_key'));
        $this->assertNull($attributes->get('messaging.rabbitmq.destination.routing_key'), 'the deprecated name');
    }

    public function testAnAmqpStampOnAMessageNotSentToRabbitMqNamesNoRoutingKey(): void
    {
        if (!class_exists(AmqpStamp::class)) {
            $this->markTestSkipped('symfony/amqp-messenger is not installed');

            return;
        }

        $event = new SendMessageToTransportsEvent((new Envelope(new \stdClass()))->with(new AmqpStamp('places.searched')), ['async' => new \stdClass()]);

        $this->subscriber->onSend($event);
        $this->subscriber->onSent($event);

        $this->assertNull($this->exporter->getSpans()[0]->getAttributes()->get('rabbitmq.destination.routing_key'));
    }

    public function testAMessageWithNoRoutingKeyNamesNone(): void
    {
        if (!class_exists(AmqpStamp::class)) {
            $this->markTestSkipped('symfony/amqp-messenger is not installed');

            return;
        }

        $event = new SendMessageToTransportsEvent((new Envelope(new \stdClass()))->with(new AmqpStamp()), ['async' => $this->createStub(AmqpSender::class)]);

        $this->subscriber->onSend($event);
        $this->subscriber->onSent($event);

        $this->assertNull($this->exporter->getSpans()[0]->getAttributes()->get('rabbitmq.destination.routing_key'));
    }

    public function testANestedDispatchEndsItsOwnSpanFirst(): void
    {
        $outer = new SendMessageToTransportsEvent(new Envelope(new \stdClass()), ['async' => new \stdClass()]);
        $inner = new SendMessageToTransportsEvent(new Envelope(new \ArrayObject()), ['audit' => new \stdClass()]);

        $this->subscriber->onSend($outer);
        $this->subscriber->onSend($inner);
        $this->subscriber->onSent($inner);
        $this->subscriber->onSent($outer);

        $spans = $this->exporter->getSpans();
        $this->assertSame(['audit', 'async'], array_map(static fn ($s) => $s->getAttributes()->get('messaging.destination.name'), $spans), 'the inner ended first');
        $this->assertSame($spans[1]->getContext()->getTraceId(), $spans[0]->getContext()->getTraceId());
        $this->assertSame($spans[1]->getContext()->getSpanId(), $spans[0]->getParentSpanId(), 'the inner message is sent under the outer');
    }

    public function testAMessageWithNoTransportStartsNothingAndLeavesNothingOpen(): void
    {
        $event = new SendMessageToTransportsEvent(new Envelope(new \stdClass()), []);

        $this->subscriber->onSend($event);
        $this->subscriber->onSent($event);

        $this->assertSame([], $this->exporter->getSpans());
    }

    public function testResetEndsWhatAThrowingListenerLeftOpen(): void
    {
        $event = new SendMessageToTransportsEvent(new Envelope(new \stdClass()), ['async' => new \stdClass()]);

        $this->subscriber->onSend($event); // onSent never runs
        $this->subscriber->reset();

        $this->assertCount(1, $this->exporter->getSpans());
        $this->subscriber->reset();
        $this->assertCount(1, $this->exporter->getSpans(), 'nothing left to end');
    }

    public function testTheMessageCarriesTheContextOfItsProducerSpan(): void
    {
        $event = new SendMessageToTransportsEvent(new Envelope(new \stdClass()), ['async' => new \stdClass()]);

        $this->subscriber->onSend($event);
        $stamp = $event->getEnvelope()->last(TraceContextStamp::class);
        $this->subscriber->onSent($event);

        $span = $this->exporter->getSpans()[0];
        $this->assertStringContainsString($span->getContext()->getSpanId(), $stamp->getTraceParent());
    }

    public function testAConsumedMessageIsKnownByItsClassToTheContentFilters(): void
    {
        $envelope = (new Envelope(new \ArrayObject()))->with(new ReceivedStamp('async'));

        $this->subscriber->onConsume(new WorkerMessageReceivedEvent($envelope, 'async'));
        $this->subscriber->onHandled(new \Symfony\Component\Messenger\Event\WorkerMessageHandledEvent($envelope, 'async')); // ends the span and its scope

        $this->assertSame('message', $this->main->getOperationKind());
        $this->assertSame(\ArrayObject::class, $this->main->getOperationSubject(), 'what tracing.message.blacklist matches');

        $this->main->reset();
        $this->assertNull($this->main->getOperationSubject(), 'a worker does not carry it into the next message');
    }

    public function testAConsumedMessageUsesOpenTelemetrysNames(): void
    {
        $envelope = (new Envelope(new \stdClass()))->with(new ReceivedStamp('async'));
        $event = new WorkerMessageReceivedEvent($envelope, 'async');

        $this->subscriber->onConsume($event);
        $this->subscriber->onHandled(new \Symfony\Component\Messenger\Event\WorkerMessageHandledEvent($envelope, 'async'));

        $span = $this->exporter->getSpans()[0];
        $this->assertSame(SpanKind::KIND_CONSUMER, $span->getKind());
        foreach (['messaging.operation.name', 'messaging.operation.type'] as $key) {
            $this->assertSame('process', $span->getAttributes()->get($key), $key);
        }
        $this->assertSame('async', $span->getAttributes()->get('messaging.destination.name'));
        foreach (['messaging.operation', 'messaging.consumer_id', 'messaging.destination', 'messaging.system'] as $old) {
            $this->assertNull($span->getAttributes()->get($old), "$old is gone");
        }
        $this->assertNull($span->getAttributes()->get('error.type'));
    }

    public function testAFailedMessageSaysWhatFailed(): void
    {
        $envelope = (new Envelope(new \stdClass()))->with(new ReceivedStamp('async'));

        $this->subscriber->onConsume(new WorkerMessageReceivedEvent($envelope, 'async'));
        $this->subscriber->onHandled(new WorkerMessageFailedEvent($envelope, 'async', new \DomainException('no')));

        $this->assertSame(\DomainException::class, $this->exporter->getSpans()[0]->getAttributes()->get('error.type'));
    }
}
