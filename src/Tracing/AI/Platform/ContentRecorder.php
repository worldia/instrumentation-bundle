<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\AI\Platform;

use Instrumentation\OnDemand\OnDemandTrigger;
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

    /** The most an attribute holds, in bytes: the oldest messages of a longer conversation are left out. */
    private const MAX_BYTES = 65536;

    public function __construct(
        private readonly string $capture = self::CAPTURE_OFF,
        private readonly int $maxLength = 4000,
        private readonly OnDemandTrigger|null $onDemand = null,
    ) {
    }

    /** Whether the call being made has its content captured: always, or only the request an operator asked for (`instrumentation.on_demand`). */
    public function capturing(): bool
    {
        return self::CAPTURE_ALWAYS === $this->capture || (self::CAPTURE_ON_DEMAND === $this->capture && true === $this->onDemand?->isOn());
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
            $messages[] = ['role' => 'user', 'parts' => [['type' => 'blob', 'modality' => get_debug_type($input)]]];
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
        return ['gen_ai.output.messages' => $this->encode($this->outputMessages($result))];
    }

    /**
     * Why the model stopped, as far as the kind of result says: `tool_call` for a call of a tool, `stop` for an answer.
     *
     * @return list<string>
     */
    public static function finishReasons(ResultInterface $result): array
    {
        if ($result instanceof ChoiceResult) {
            return array_values(array_map(static fn (ResultInterface $choice): string => self::finishReasons($choice)[0], $result->getContent()));
        }
        if ($result instanceof MultiPartResult) {
            return [null !== $result->asToolCallResult() ? 'tool_call' : 'stop'];
        }

        return [$result instanceof ToolCallResult ? 'tool_call' : 'stop'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function outputMessages(ResultInterface $result): array
    {
        if ($result instanceof ChoiceResult) {
            return array_merge(...array_map($this->outputMessages(...), $result->getContent()));
        }

        return [['role' => 'assistant', 'parts' => $this->resultParts($result), 'finish_reason' => self::finishReasons($result)[0]]];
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

        // A stream is not read here (it would be consumed): it, and any other kind of result, is named.
        return [['type' => 'blob', 'modality' => (new \ReflectionClass($result))->getShortName()]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function messageParts(MessageInterface $message): array
    {
        if ($message instanceof ToolCallMessage) {
            return [['type' => 'tool_call_response', 'id' => $message->getToolCall()->getId(), 'response' => $this->cut((string) $message->asText())]];
        }

        $content = $message->getContent();
        $parts = [];
        foreach (\is_array($content) ? $content : [$content] as $item) {
            $parts[] = match (true) {
                \is_string($item) => ['type' => 'text', 'content' => $this->cut($item)],
                $item instanceof Text => ['type' => 'text', 'content' => $this->cut($item->getText())],
                $item instanceof ToolCall => $this->toolCallPart($item),
                $item instanceof Thinking => ['type' => 'reasoning', 'content' => $this->cut($item->getContent())],
                $item instanceof ContentInterface => ['type' => 'blob', 'modality' => $this->modality($item)],
                default => null,
            };
        }
        if ($message instanceof AssistantMessage && $message->hasToolCalls()) {
            foreach ($message->getToolCalls() as $call) {
                $parts[] = $this->toolCallPart($call);
            }
        }

        return array_values(array_unique(array_filter($parts), \SORT_REGULAR));
    }

    /**
     * @return array<string, mixed>
     */
    private function toolCallPart(ToolCall $call): array
    {
        $arguments = (string) json_encode($call->getArguments(), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PARTIAL_OUTPUT_ON_ERROR);

        return [
            'type' => 'tool_call',
            'id' => $call->getId(),
            'name' => $call->getName(),
            'arguments' => \strlen($arguments) > $this->maxLength ? $this->cut($arguments) : $call->getArguments(),
        ];
    }

    private function modality(ContentInterface $content): string
    {
        return match (true) {
            $content instanceof Image, $content instanceof ImageUrl => 'image',
            $content instanceof Audio => 'audio',
            $content instanceof Video => 'video',
            $content instanceof Document, $content instanceof DocumentUrl, $content instanceof File => 'file',
            default => (new \ReflectionClass($content))->getShortName(),
        };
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
