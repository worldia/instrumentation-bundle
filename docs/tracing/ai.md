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
```

- `on_demand`: only the request that carries the on-demand token (`instrumentation.on_demand`) has its calls captured, and no other.
- `always`: every call.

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
