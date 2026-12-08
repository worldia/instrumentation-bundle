# Trace the AI platforms

With `tracing.ai.enabled`, every `ai.platform` of the container (Symfony AI) is traced: one client span per model call, ended once its
result is read.

## The span

It follows OpenTelemetry's GenAI conventions.

| | |
| --- | --- |
| Name | `{operation} {model}`: `chat claude-haiku-5-5` |
| `gen_ai.operation.name` | `chat`, `embeddings` or `generate_content`, from what the model does (its capabilities); the caller's own with the `extra.operation_name` option |
| `gen_ai.provider.name` | from the bridge the model lives in: `anthropic`, `gcp.gemini`, `gcp.vertex_ai`, `openai`...; absent when the model is outside any bridge |
| `gen_ai.request.model` | the model asked for |
| `gen_ai.request.*` | `temperature`, `max_tokens`, `top_p`, `top_k`, `frequency_penalty`, `presence_penalty`, `seed` and `stop_sequences`, when the call's options say them (a bridge's own name for it is read too: `max_output_tokens`...) |
| `gen_ai.response.model` | the model that answered, as the provider says it |
| `gen_ai.response.finish_reasons` | `stop` for an answer, `tool_call` for a call of a tool: inferred from the kind of result, the platform does not give the provider's; absent for a stream or any result that is neither |
| `gen_ai.usage.input_tokens`, `gen_ai.usage.output_tokens` | the usage |
| `gen_ai.usage.cache_read.input_tokens`, `gen_ai.usage.cache_creation.input_tokens`, `gen_ai.usage.reasoning.output_tokens` | when the provider reports them |
| `ai.platform.name` | the platform's name in the application (the `ai.platform` tag's name): this bundle's, not a convention's |

`gen_ai.system`, which used to hold the platform's name, is deprecated by the conventions for `gen_ai.provider.name` and is no longer set.

## The content (opt-in)

Off by default: a prompt holds the traveller's trip and personal data, and a trace is read by more people than a conversation is.

```yaml
instrumentation:
  tracing:
    ai:
      enabled: true
      content:
        capture: off       # off | on_demand | always
        max_length: 4000   # characters of a text kept
        exclude: []        # system_instructions | tool_arguments | tool_results | reasoning
        request:           # the same two lists for request, command and message
          whitelist: []    # regex, captured with on_demand without the token
          blacklist: []    # regex, never captured
        command: { whitelist: [], blacklist: [] }
        message: { whitelist: [], blacklist: [] }
```

- `on_demand`: only the request that carries the on-demand token (`instrumentation.on_demand`) has its calls captured, and no other.
- `always`: every call.

### Choosing what is captured: `request`, `command`, `message`

Each kind of operation has a `whitelist` and a `blacklist` of regular expressions, matched like the `blacklist` of `tracing.request`,
`tracing.command` and `tracing.message` match: a **request** by its path (`/api/trips`), a **command** by its name (`app:reference:enrich`),
a **message** by the class of the message (`App\Reference\EnrichMessage`).

| `capture` | a call is captured when |
| --- | --- |
| `off` | never, whatever the lists say |
| `on_demand` | the request carries the on-demand token, **or** the operation is whitelisted; **never** when it is blacklisted |
| `always` | always, **except** when the operation is blacklisted |

- The `blacklist` wins over everything, the token included: it is the privacy switch (an operator who asks for a trace does not read the
  payments' prompts), unlike the sampling `blacklist`s, which an `x-trace` header overrides.
- A command or a message carries no token, so with `on_demand` the whitelist is the only way they are captured, e.g. the messages of a batch job
  over reference data (`'^App\\Reference\\'`), while the traveller's own requests stay on demand.
- A call made outside a request, a command or a message (no operation) is never matched by a list.
- A pattern is used between `|` delimiters, as the other `blacklist`s of the bundle use it: no `|` alternation (list two patterns), a backslash of a class name is `\\` in a single-quoted YAML string (`'^App\\Reference\\'`), the parentheses balance. **A pattern that does not compile is refused when the container is built**, never ignored: a blacklist that silently matched nothing would capture what it was meant to hide (and a recorder built by hand treats such a blacklist as matching everything of its kind).
- The subject is known from the start of the operation: a request by its path as soon as it is received (routed or not), a command by its name (`unknown-command` without one), a message by its class when the worker receives it. A sub-request does not change it.

A captured call has, as JSON in the conventions' message format:

| | |
| --- | --- |
| `gen_ai.system_instructions` | the system messages: `[{"type":"text","content":"..."}]` |
| `gen_ai.input.messages` | the other messages: `[{"role":"user","parts":[{"type":"text","content":"..."}]}]`; a tool call is a `tool_call` part, its answer a `tool_call_response` one |
| `gen_ai.output.messages` | the answer: `[{"role":"assistant","parts":[...],"finish_reason":"stop"}]`, a message for each choice |

`exclude` leaves out the system instructions, the arguments of the tool calls (their name stays), the tools' results or the model's reasoning. There is **no redaction** of what is kept: a prompt, a tool's arguments and an answer are put in as they are said, so `always` ships whatever the travellers write to the trace backend. A system message that is a template is captured as it renders.

An image, an audio or a document is named (`{"type":"blob","modality":"image"}`), never put in. A text longer than `max_length` is cut
(`...`), as is a tool call's arguments; a conversation too long for an attribute (64 KB) loses its oldest messages. A stream is not read
(it would be consumed): it is named like a binary.

## Agents and tools

An `ai.agent` service is wrapped in an `invoke_agent {name}` span and its `ai.toolbox` in an `execute_tool {name}` span for each tool call
(`gen_ai.tool.name`, `gen_ai.tool.call.id`). Where the content is captured, a tool's arguments and its result are on its span
(`gen_ai.tool.call.arguments`, `gen_ai.tool.call.result`; `exclude` leaves them out with `tool_arguments` and `tool_results`). The work is
bounded whatever a tool returns: a text is cut at `max_length`, a list or map keeps its first 50 entries, nesting stops at 6 levels, and an
object is its class (its properties are not read, a `JsonSerializable` is not called). An exception of a tool keeps its message and trace off
the span unless the content is captured (they can hold the call's arguments).

Code that runs an agent loop itself (a runner that builds its toolbox for each run, which the decorations cannot reach) uses the `GenAiSpans`
service for the same spans: `startAgent($name)` around the run, `startTool($name, $callId, $arguments, parent: $span)` and `endTool($span,
$result, $error)` around each call. The caller adds its own attributes to the span it gets and activates the agent's span around the run to
nest what it does under it.

## The input tokens

`gen_ai.usage.input_tokens` (and the `gen_ai.client.token.usage` metric) counts all the input, the cached tokens too, as the conventions say.
A provider that reports its prompt cache apart (Anthropic) has the tokens read from the cache and written to it added to its prompt tokens;
one that counts them in the prompt (Gemini) is left as it is.
