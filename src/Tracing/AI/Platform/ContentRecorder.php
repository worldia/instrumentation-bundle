<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\AI\Platform;

use Instrumentation\OnDemand\OnDemandTrigger;
use Instrumentation\Tracing\Bridge\MainSpanContextInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Audio;
use Symfony\AI\Platform\Message\Content\ContentInterface;
use Symfony\AI\Platform\Message\Content\Document;
use Symfony\AI\Platform\Message\Content\DocumentUrl;
use Symfony\AI\Platform\Message\Content\File;
use Symfony\AI\Platform\Message\Content\Image;
use Symfony\AI\Platform\Message\Content\ImageUrl;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Content\Video;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\Role;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Result\ChoiceResult;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;

/**
 * What was said to a model and what it answered, as the GenAI conventions' content attributes of its span: `gen_ai.input.messages`,
 * `gen_ai.system_instructions` and `gen_ai.output.messages`, JSON in the conventions' message format. Opt-in (`tracing.ai.content`): a
 * prompt holds the traveller's trip, and a trace is read by more people than a conversation is. Binary content (an image, a document) is
 * named, never put in; a text is cut at `max_length` characters, and a conversation too long for an attribute loses its oldest messages.
 */
final class ContentRecorder
{
    public const CAPTURE_OFF = 'off';
    public const CAPTURE_ON_DEMAND = 'on_demand';
    public const CAPTURE_ALWAYS = 'always';

    /** What a tool's arguments or result keep when they are encoded: this many levels, this many entries of a list or map. */
    private const MAX_DEPTH = 6;
    private const MAX_ENTRIES = 50;

    /** The most an attribute holds, in bytes: the oldest messages of a longer conversation are left out. */
    private const MAX_BYTES = 65536;

    public function __construct(
        private readonly string $capture = self::CAPTURE_OFF,
        private readonly int $maxLength = 4000,
        private readonly OnDemandTrigger|null $onDemand = null,
        /** @var list<string> what is left out: `system_instructions`, `tool_arguments`, `tool_results`, `reasoning` */
        private readonly array $exclude = [],
        private readonly MainSpanContextInterface|null $main = null,
        /** @var array<string, array{whitelist?: list<string>, blacklist?: list<string>}> by kind of operation (request, command, message) */
        private readonly array $filters = [],
    ) {
    }

    /**
     * Whether the call being made has its content captured. Never when `off`, nor when the operation being handled is blacklisted (its kind's
     * `blacklist`, matched like `tracing.<kind>.blacklist` matches it: a request's path, a command's name, a message's class), token or not:
     * the privacy switch wins. Else every call with `always`; with `on_demand`, the request an operator asked for (`instrumentation.on_demand`),
     * and the operations that are whitelisted (work that holds no traveller's data, a message of a batch job: a command or a message carries
     * no token, so the whitelist is the only way they are captured).
     */
    public function capturing(): bool
    {
        if (!\in_array($this->capture, [self::CAPTURE_ON_DEMAND, self::CAPTURE_ALWAYS], true)) {
            return false;
        }

        $filter = $this->filters[$this->main?->getOperationKind() ?? ''] ?? [];
        $subject = $this->main?->getOperationSubject() ?? '';

        // A pattern that does not compile (the container refuses it, but a hand-built recorder may hold one) is a blacklist that matches: the
        // privacy switch fails closed. In a whitelist it matches nothing.
        if ($this->matches($filter['blacklist'] ?? [], $subject, true)) {
            return false;
        }

        return self::CAPTURE_ALWAYS === $this->capture
            || true === $this->onDemand?->isOn()
            || $this->matches($filter['whitelist'] ?? [], $subject, false);
    }

    /**
     * @param list<string> $patterns
     * @param bool         $whenInvalid what a pattern that does not compile counts as
     */
    private function matches(array $patterns, string $subject, bool $whenInvalid): bool
    {
        if ('' === $subject) {
            return false;
        }

        foreach ($patterns as $pattern) {
            $match = @preg_match("|$pattern|", $subject);
            if (false === $match ? $whenInvalid : 1 === $match) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed>|string|object $input
     *
     * @return array<non-empty-string, string>
     */
    public function input(array|string|object $input): array
    {
        $messages = [];
        $system = [];

        if ($input instanceof MessageBag) {
            foreach ($input->getMessages() as $message) {
                if ($message instanceof SystemMessage) {
                    if ($this->excludes('system_instructions')) {
                        continue;
                    }
                    $system[] = ['type' => 'text', 'content' => $this->cut((string) $message->getContent())];
                    continue;
                }
                $messages[] = ['role' => $this->role($message), 'parts' => $this->messageParts($message)];
            }
        } elseif (\is_string($input)) {
            $messages[] = ['role' => 'user', 'parts' => [['type' => 'text', 'content' => $this->cut($input)]]];
        } elseif (\is_array($input)) {
            foreach ($input as $item) {
                $messages[] = ['role' => 'user', 'parts' => [['type' => 'text', 'content' => $this->cut(\is_string($item) ? $item : '['.get_debug_type($item).']')]]];
            }
        } else {
            $messages[] = ['role' => 'user', 'parts' => [['type' => 'unsupported']]];
        }

        $attributes = ['gen_ai.input.messages' => $this->encode($messages)];
        if ([] !== $system) {
            $attributes['gen_ai.system_instructions'] = $this->encode($system);
        }

        return $attributes;
    }

    /**
     * @return array<non-empty-string, string>
     */
    public function output(ResultInterface $result): array
    {
        $messages = $this->outputMessages($result);

        return [] === $messages ? [] : ['gen_ai.output.messages' => $this->encode($messages)];
    }

    /**
     * The arguments of a tool call, `gen_ai.tool.call.arguments`: JSON, bounded (see {@see bounded()}), cut at `max_length` (then a string,
     * not an object).
     *
     * @param array<array-key, mixed> $arguments
     *
     * @return array<non-empty-string, string>
     */
    public function toolArguments(array $arguments): array
    {
        if ($this->excludes('tool_arguments')) {
            return [];
        }

        return ['gen_ai.tool.call.arguments' => $this->cut($this->boundedJson((object) $arguments))];
    }

    /**
     * What a tool returned, `gen_ai.tool.call.result`: a string as it is, anything else as bounded JSON, cut at `max_length`.
     *
     * @return array<non-empty-string, string>
     */
    public function toolResult(mixed $result): array
    {
        if ($this->excludes('tool_results')) {
            return [];
        }

        return ['gen_ai.tool.call.result' => $this->cut(\is_string($result) ? $result : $this->boundedJson($result))];
    }

    private function boundedJson(mixed $value): string
    {
        return (string) json_encode($this->bounded($value, 0), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * What a value is worth putting on a span before it is encoded, so the work is bounded whatever a tool returns: a text is cut, a list or a
     * map keeps its first entries, nesting stops at a few levels, and an object is its class (its properties are not read, and a
     * `JsonSerializable` is not called: either could reach the database).
     */
    private function bounded(mixed $value, int $depth): mixed
    {
        return match (true) {
            \is_string($value) => $this->cut($value),
            \is_scalar($value) || null === $value => $value,
            \is_array($value) => $depth >= self::MAX_DEPTH ? '[...]' : $this->boundedEntries($value, $depth),
            $value instanceof \stdClass => $depth >= self::MAX_DEPTH ? '[...]' : (object) $this->boundedEntries((array) $value, $depth),
            default => '['.get_debug_type($value).']',
        };
    }

    /**
     * @param array<array-key, mixed> $entries
     *
     * @return array<array-key, mixed>
     */
    private function boundedEntries(array $entries, int $depth): array
    {
        $kept = [];
        foreach ($entries as $key => $entry) {
            if (\count($kept) >= self::MAX_ENTRIES) {
                $kept['...'] = \sprintf('%d more', \count($entries) - self::MAX_ENTRIES);
                break;
            }
            $kept[$key] = $this->bounded($entry, $depth + 1);
        }

        return $kept;
    }

    /**
     * Why the model stopped, as far as the kind of result says: `tool_call` for a call of a tool, `stop` for an answer; none for a result
     * that is neither (a stream, a binary, a reasoning): the platform does not say why those ended.
     *
     * @return list<string>
     */
    public static function finishReasons(ResultInterface $result): array
    {
        if ($result instanceof ChoiceResult) {
            return array_merge(...array_map(self::finishReasons(...), $result->getContent()));
        }
        if ($result instanceof MultiPartResult) {
            return [null !== $result->asToolCallResult() ? 'tool_call' : 'stop'];
        }
        if ($result instanceof ToolCallResult) {
            return ['tool_call'];
        }

        return $result instanceof TextResult || $result instanceof ObjectResult ? ['stop'] : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function outputMessages(ResultInterface $result): array
    {
        if ($result instanceof ChoiceResult) {
            return array_merge(...array_map($this->outputMessages(...), $result->getContent()));
        }

        $reasons = self::finishReasons($result);
        if ([] === $reasons) {
            return [];
        }

        return [['role' => 'assistant', 'parts' => $this->resultParts($result), 'finish_reason' => $reasons[0]]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resultParts(ResultInterface $result): array
    {
        if ($result instanceof TextResult) {
            return [['type' => 'text', 'content' => $this->cut($result->getContent())]];
        }
        if ($result instanceof ObjectResult) {
            return [['type' => 'text', 'content' => $this->cut((string) json_encode($result->getContent(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PARTIAL_OUTPUT_ON_ERROR))]];
        }
        if ($result instanceof ToolCallResult) {
            return array_values(array_map($this->toolCallPart(...), $result->getContent()));
        }
        if ($result instanceof MultiPartResult) {
            return array_merge(...array_map($this->resultParts(...), $result->getContent()));
        }

        // A stream is not read here (it would be consumed), and nothing else is known: no part.
        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function messageParts(MessageInterface $message): array
    {
        if ($message instanceof ToolCallMessage) {
            return [['type' => 'tool_call_response', 'id' => $message->getToolCall()->getId(), 'response' => $this->excludes('tool_results') ? '[left out]' : $this->cut((string) $message->asText())]];
        }

        $content = $message->getContent();
        $parts = [];
        foreach (\is_array($content) ? $content : [$content] as $item) {
            $parts[] = match (true) {
                \is_string($item) => ['type' => 'text', 'content' => $this->cut($item)],
                $item instanceof Text => ['type' => 'text', 'content' => $this->cut($item->getText())],
                $item instanceof ToolCall => $this->toolCallPart($item),
                $item instanceof Thinking => $this->excludes('reasoning') ? null : ['type' => 'reasoning', 'content' => $this->cut($item->getContent())],
                $item instanceof ContentInterface => $this->nonText($item),
                default => null,
            };
        }
        // The calls are in the content already, or only in the message's own list.
        if ($message instanceof AssistantMessage && $message->hasToolCalls() && [] === array_filter($parts, static fn (mixed $part): bool => \is_array($part) && 'tool_call' === $part['type'])) {
            foreach ($message->getToolCalls() as $call) {
                $parts[] = $this->toolCallPart($call);
            }
        }

        return array_values(array_filter($parts));
    }

    /**
     * @return array<string, mixed>
     */
    private function toolCallPart(ToolCall $call): array
    {
        $part = ['type' => 'tool_call', 'id' => $call->getId(), 'name' => $call->getName()];
        if ($this->excludes('tool_arguments')) {
            return $part;
        }

        $arguments = (string) json_encode($call->getArguments(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PARTIAL_OUTPUT_ON_ERROR);
        // An object, as the conventions say, even with no argument; a long one is a (cut) string.
        $part['arguments'] = \strlen($arguments) > $this->maxLength ? $this->cut($arguments) : (object) $call->getArguments();

        return $part;
    }

    /**
     * A content that is not text, named: the conventions' modality (image, audio, video) where it has one.
     *
     * @return array<string, string>
     */
    private function nonText(ContentInterface $content): array
    {
        return match (true) {
            $content instanceof Image, $content instanceof ImageUrl => ['type' => 'blob', 'modality' => 'image'],
            $content instanceof Audio => ['type' => 'blob', 'modality' => 'audio'],
            $content instanceof Video => ['type' => 'blob', 'modality' => 'video'],
            $content instanceof Document, $content instanceof DocumentUrl, $content instanceof File => ['type' => 'file'],
            default => ['type' => 'unsupported'],
        };
    }

    private function excludes(string $what): bool
    {
        return \in_array($what, $this->exclude, true);
    }

    private function role(MessageInterface $message): string
    {
        return match ($message->getRole()) {
            Role::System => 'system',
            Role::Assistant => 'assistant',
            Role::ToolCall => 'tool',
            default => 'user',
        };
    }

    private function cut(string $text): string
    {
        return mb_strlen($text) > $this->maxLength ? mb_substr($text, 0, $this->maxLength).'...' : $text;
    }

    /**
     * @param list<array<string, mixed>> $messages
     */
    private function encode(array $messages): string
    {
        $flags = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PARTIAL_OUTPUT_ON_ERROR;
        $json = (string) json_encode($messages, $flags);
        while (\strlen($json) > self::MAX_BYTES && \count($messages) > 1) {
            array_shift($messages);
            $json = (string) json_encode($messages, $flags);
        }

        return $json;
    }
}
