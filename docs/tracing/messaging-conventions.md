# Messaging spans

A message is traced on both sides of its transport, following OpenTelemetry's messaging conventions:

| Side | Span | Kind | Attributes |
| --- | --- | --- | --- |
| Dispatch | `message <Class> send`, one for the message | `PRODUCER` | `messaging.operation.name` and `messaging.operation.type` (`send`), `messaging.destination.name` (the transport; with several, the first, and all in `messenger.transports`), `messaging.system.name` (`redis`, `rabbitmq`, when known), `messenger.message` |
| Worker | `message <Class> process` | `CONSUMER` | `messaging.operation.name` and `messaging.operation.type` (`process`), `messaging.destination.name`, `messaging.client.id`, `messaging.system.name`, `messaging.message.id`, `messenger.*`; `error.type` when the handler failed |

The producer span marks the moment of the send: Messenger dispatches its event before the transports run, so its duration is not the
broker's, and a transport failure is not recorded on it. It is the one active when the message is stamped, so the trace context a message carries is the publish's, and the
consumer (a link by default, see [link strategy](link-strategy-for-message.md)) continues from it.

`messaging.destination`, `messaging.operation` and `messaging.consumer_id`, which these names replace, are still emitted on the consumer
span for one release, as `messaging.system` is next to `messaging.system.name`. Move queries and dashboards to the new names.
