# Trace the cache pools

Off by default. With `tracing.cache.enabled`, every cache pool of the container (the services tagged `cache.pool`: `cache.app`,
`cache.system` and the application's own) is decorated with a recorder, and what is asked of it is traced. It needs `symfony/cache`.

```yaml
instrumentation:
  tracing:
    cache:
      enabled: true
      active: true          # runtime switch, e.g. '%env(bool:CACHE_TRACING_ACTIVE)%'
      pools: []             # by name; every pool when empty
      exclude: []           # pools not traced at all: cache.messenger.restart_workers_signal, say
      min_duration_ms: 5    # the shortest operation that is a span of its own
      misses_are_spans: false
```

## What is traced

A request, command or message runs hundreds of cache operations, and a span for each is unbounded (the same trap as one span per
database statement). So every operation is **counted** on the main span, and only some are **spans**:

| On the main span | |
| --- | --- |
| `cache.operations.count` | operations made |
| `cache.hits`, `cache.misses` | reads that found, or did not find, their item |
| `cache.operations.spans` | how many of them are spans |

An operation is a span when it lasted at least `min_duration_ms`, as a database statement is: a miss that computes something (a `get` with a
callback is a miss when the callback ran, and then lasts as long as it did) is slow enough to be one, and the fast ones, hits and misses, are
only counted on the request. `misses_are_spans: true` makes every miss a span whatever its duration: not for a cache that misses by design.
`min_duration_ms: 0` makes every operation a span, for a short time and a narrow `pools`.

`exclude` leaves pools out altogether (they are not decorated, so not even counted): one asked a thousand times an hour for nothing is noise
whatever its duration, like the Messenger worker's restart signal (`cache.messenger.restart_workers_signal`, a miss on every loop of an idle worker).

A span is named `<operation> <pool>` (`get cache.app`), is a client span started when the operation was, and has:

| Attribute | |
| --- | --- |
| `cache.pool` | the pool's name |
| `cache.operation.name` | `get`, `has`, `put`, `delete`, `clear` or `invalidate_tags` |
| `cache.key` | the key, for an operation on one |
| `cache.key.count` | how many, for an operation on several |
| `cache.hit` | whether a read of one key found it |
| `cache.hit.count`, `cache.miss.count` | the same, for a read of several keys, once its items have been read |

OpenTelemetry has no convention for a cache; these names are this bundle's, chosen as the cache views of the tracing backends read
them (Sentry's Backend > Caches lists spans by operation and reads `cache.hit` and `cache.key`). A backend that wants its own
attributes maps these ones.

`enabled` is read when the container is built; `active` is the runtime switch, so one image traces its caches where an environment variable says so (the pools are decorated either way, and record nothing while it is false).

Nothing is recorded, and nothing timed, while the trace is not recording (an unsampled request).
