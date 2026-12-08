<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\Messenger\EventListener;

use Instrumentation\Semantics\Attribute\MessageAttributeProvider;
use Instrumentation\Semantics\Attribute\MessageAttributeProviderInterface;
use Instrumentation\Semantics\OperationName\MessageOperationNameResolverInterface;
use Instrumentation\Tracing\Bridge\ContextInitializer;
use Instrumentation\Tracing\Bridge\MainSpanContextInterface;
use Instrumentation\Tracing\Messenger\Stamp\AbstractDateTimeStamp;
use Instrumentation\Tracing\Messenger\Stamp\AttributesStamp;
use Instrumentation\Tracing\Messenger\Stamp\ConsumedAtStamp;
use Instrumentation\Tracing\Messenger\Stamp\HandledAtStamp;
use Instrumentation\Tracing\Messenger\Stamp\PropagationStrategyStamp;
use Instrumentation\Tracing\Messenger\Stamp\SentAtStamp;
use Instrumentation\Tracing\Messenger\Stamp\TraceContextStamp;
use Instrumentation\Tracing\TracerAwareTrait;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Trace\Span;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\AbstractWorkerMessageEvent;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Contracts\Service\ResetInterface;

class MessageEventSubscriber implements EventSubscriberInterface, ResetInterface
{
    use TracerAwareTrait;

    private bool $createSubSpan = true;
    private ScopeInterface|null $consumptionScope = null;

    /**
     * The producer spans being stamped, innermost last (a nested dispatch pushes its own); false where there was nothing to start.
     *
     * @var list<array{SpanInterface, ScopeInterface}|false>
     */
    private array $sendScopes = [];

    /**
     * @var \SplObjectStorage<SpanInterface, ScopeInterface>
     */
    private \SplObjectStorage $scopes;

    public static function getSubscribedEvents(): array
    {
        return [
            SendMessageToTransportsEvent::class => [['onSend', 512], ['onSent', -512]],
            WorkerMessageReceivedEvent::class => [['onConsume', 512]], // before all SF listeners
            WorkerMessageHandledEvent::class => [['onHandled', -512]],
            WorkerMessageFailedEvent::class => [['onHandled', -512]],
        ];
    }

    public function __construct(
        protected TracerProviderInterface $tracerProvider,
        private readonly MainSpanContextInterface $mainSpanContext,
        private readonly MessageOperationNameResolverInterface $operationNameResolver,
        private readonly MessageAttributeProviderInterface $attributeProvider,
        private readonly bool $flushAfterHandling = true,
    ) {
        $this->scopes = new \SplObjectStorage();
    }

    public function onSend(SendMessageToTransportsEvent $event): void
    {
        // The producer span is the active one when the message is stamped, so the consumer's link points at the publish.
        $this->startSendSpans($event);

        $event->setEnvelope($event->getEnvelope()
            ->with(new TraceContextStamp())
            ->with(new SentAtStamp())
        );
    }

    public function onSent(SendMessageToTransportsEvent $event): void
    {
        // The last span started is the first to end, whatever was dispatched in between.
        $this->endLastSendSpan();
    }

    /**
     * Spans left open (a listener between the two events threw) must not outlive the message: the worker resets its services after each.
     */
    public function reset(): void
    {
        while ([] !== $this->sendScopes) {
            $this->endLastSendSpan();
        }
    }

    private function endLastSendSpan(): void
    {
        $open = array_pop($this->sendScopes);

        if (\is_array($open)) {
            [$span, $scope] = $open;
            $scope->detach();
            $span->end();
        }
    }

    /**
     * One producer span for the message (OpenTelemetry messaging conventions: kind PRODUCER, operation `send`, the destination named by
     * `messaging.destination.name`), active when the message is stamped so the context it carries is the publish's. A message routed to
     * several transports names the first as its destination and lists all in `messenger.transports`. It marks the moment of the send (the
     * event is dispatched before the senders run): its duration is not the broker's.
     */
    private function startSendSpans(SendMessageToTransportsEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $senders = $event->getSenders();

        // The event is also dispatched when nothing is routed to a transport.
        if ([] === $senders) {
            $this->sendScopes[] = false;

            return;
        }

        $aliases = array_values(array_filter(array_keys($senders), 'is_string'));
        $attributes = [
            'messaging.operation.name' => 'send',
            'messaging.operation.type' => 'send',
            'messenger.message' => \get_class($envelope->getMessage()),
        ];

        if ([] !== $aliases) {
            $attributes['messaging.destination.name'] = $aliases[0];
        }
        if (\count($aliases) > 1) {
            $attributes['messenger.transports'] = $aliases;
        }
        if (null !== $system = $this->getSystem(reset($senders))) {
            $attributes['messaging.system.name'] = $system;
        }
        if ('rabbitmq' === $system && null !== $routingKey = $this->getRoutingKey($envelope)) {
            $attributes[MessageAttributeProvider::RABBITMQ_DESTINATION_ROUTING_KEY] = $routingKey;
        }

        $span = $this->getTracer()
            ->spanBuilder($this->operationNameResolver->getOperationName($envelope, 'send'))
            ->setSpanKind(SpanKind::KIND_PRODUCER)
            ->setAttributes($attributes)
            ->startSpan();

        $this->sendScopes[] = [$span, $span->activate()];
    }

    /** The routing key the message is published under, when it carries one for RabbitMQ (its `AmqpStamp`). */
    private function getRoutingKey(Envelope $envelope): string|null
    {
        $stamp = $envelope->last(\Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp::class); // @phpstan-ignore-line
        $routingKey = null === $stamp ? '' : (string) $stamp->getRoutingKey(); // @phpstan-ignore-line

        return '' === $routingKey ? null : $routingKey;
    }

    private function getSystem(object $sender): string|null
    {
        return match (true) {
            $sender instanceof \Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransport, // @phpstan-ignore-line
            $sender instanceof \Symfony\Component\Messenger\Bridge\Redis\Transport\RedisSender => 'redis', // @phpstan-ignore-line
            $sender instanceof \Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpTransport, // @phpstan-ignore-line
            $sender instanceof \Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpSender => 'rabbitmq', // @phpstan-ignore-line
            default => null,
        };
    }

    public function onConsume(WorkerMessageReceivedEvent $event): void
    {
        $this->consumptionScope = ContextInitializer::fromMessage($event->getEnvelope());

        $event->addStamps(new ConsumedAtStamp());

        $this->mainSpanContext->setOperationSubject(MainSpanContextInterface::KIND_MESSAGE, \get_class($event->getEnvelope()->getMessage()));

        $attributes = array_merge($this->getAttributes($event->getEnvelope()), [
            'messaging.operation.name' => 'process',
            'messaging.operation.type' => 'process',
            'messaging.client.id' => gethostname(),
            'messaging.destination.name' => $event->getReceiverName(),
        ]);

        if ($this->createSubSpan) {
            $operationName = $this->operationNameResolver->getOperationName(
                $event->getEnvelope(),
                'process'
            );

            $strategy = $this->getStrategy($event->getEnvelope());

            $builder = $this->getTracer()
                ->spanBuilder($operationName)
                ->setSpanKind(SpanKind::KIND_CONSUMER)
                ->setAttributes($attributes);

            if (PropagationStrategyStamp::STRATEGY_LINK === $strategy) {
                $linkContext = Span::getCurrent()->getContext();
                $builder->setParent(false)->addLink($linkContext);
            }

            $span = $builder->startSpan();
            $this->scopes[$span] = $span->activate();

            $this->mainSpanContext->setOperationName($operationName);
        } else {
            $span = Span::getCurrent();

            foreach ($attributes as $key => $value) {
                $span->setAttribute($key, $value);
            }
        }

        $this->mainSpanContext->setMainSpan($span);
    }

    public function onHandled(AbstractWorkerMessageEvent $event): void
    {
        $span = $this->mainSpanContext->getMainSpan();

        if ($event instanceof WorkerMessageFailedEvent) {
            $span->recordException($event->getThrowable());
            $span->setAttribute('error.type', \get_class($event->getThrowable()));
            $span->setStatus(StatusCode::STATUS_ERROR);
        }

        $event->addStamps(new HandledAtStamp());

        foreach ([
            'sent_at' => SentAtStamp::class,
            'consumed_at' => ConsumedAtStamp::class,
            'handled_at' => HandledAtStamp::class,
        ] as $attribute => $stampFqdn) {
            /** @var AbstractDateTimeStamp $stamp */
            if (!$stamp = $event->getEnvelope()->last($stampFqdn)) {
                continue;
            }

            $span->setAttribute('messenger.'.$attribute, $stamp->getDate()->format('Y-m-d H:i:s.u'));
        }

        if ($this->createSubSpan) {
            if (isset($this->scopes[$span])) {
                $this->scopes[$span]->detach();
                unset($this->scopes[$span]); // Free memory
            }
            $span->end();
            $this->mainSpanContext->setCurrent();
        }

        $this->consumptionScope?->detach();

        if ($this->flushAfterHandling && method_exists($this->tracerProvider, 'forceFlush')) {
            $this->tracerProvider->forceFlush();
        }
    }

    /**
     * @return array<non-empty-string,non-empty-string>|array{
     *           'messenger.message':class-string,
     *           'messenger.bus'?:string,
     *           'messaging.destination.name'?:string,
     *           'messaging.system.name'?:'rabbitmq'|'redis',
     *           'messaging.protocol'?:'AMQP',
     *           'messaging.message.id'?:string
     *         }
     */
    private function getAttributes(Envelope $envelope): array
    {
        $attributes = $this->attributeProvider->getAttributes($envelope);

        $attributes['messenger.message'] = \get_class($envelope->getMessage());

        /** @var BusNameStamp|null $stamp */
        $stamp = $envelope->last(BusNameStamp::class);
        if ($stamp) {
            $attributes['messenger.bus'] = $stamp->getBusName();
        }

        /** @var AttributesStamp|null $stamp */
        $stamp = $envelope->last(AttributesStamp::class);
        if ($stamp) {
            $attributes = array_merge($attributes, $stamp->getAttributes());
        }

        return $attributes;
    }

    private function getStrategy(Envelope $envelope): string
    {
        /** @var PropagationStrategyStamp|null $stamp */
        $stamp = $envelope->last(PropagationStrategyStamp::class);
        if ($stamp) {
            return $stamp->getStrategy();
        }

        return PropagationStrategyStamp::STRATEGY_LINK;
    }
}
