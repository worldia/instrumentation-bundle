# Messaging spans

A message is traced on both sides of its transport, following OpenTelemetry's messaging conventions:

| Side | Span | Kind | Attributes |
| --- | --- | --- | --- |
| Dispatch | `message <Class> send`, one for the message | `PRODUCER` | `messaging.operation.name` and `messaging.operation.type` (`send`), `messaging.destination.name` (the transport; with several, the first, and all in `messenger.transports`), `messaging.system.name` (`redis`, `rabbitmq`, when known), `rabbitmq.destination.routing_key` (the message's `AmqpStamp`, when it has a key), `messenger.message` |
| Worker | `message <Class> process` | `CONSUMER` | `messaging.operation.name` and `messaging.operation.type` (`process`), `messaging.destination.name`, `messaging.client.id`, `messaging.system.name`, `rabbitmq.destination.routing_key` (the key the message was published under, from RabbitMQ), `messaging.message.id`, `messenger.*`; `error.type` when the handler failed |

The producer span marks the moment of the send: Messenger dispatches its event before the transports run, so its duration is not the
broker's, and a transport failure is not recorded on it. It is the one active when the message is stamped, so the trace context a message carries is the publish's, and the
consumer (a link by default, see [link strategy](link-strategy-for-message.md)) continues from it.

## Breaking: renamed attributes are gone

The attributes OpenTelemetry's conventions renamed are no longer emitted. Move queries, dashboards and alerts to the new names:

| Gone | Use |
| --- | --- |
| `messaging.system` | `messaging.system.name` |
| `messaging.operation` | `messaging.operation.name` (and `messaging.operation.type`) |
| `messaging.destination` | `messaging.destination.name` |
| `messaging.consumer_id` | `messaging.client.id` |

Each dispatched message also has a `send` span now, and the trace context it carries is that span's, not the request's.
