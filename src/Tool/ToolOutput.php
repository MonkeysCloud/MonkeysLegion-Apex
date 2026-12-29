<?php

declare(strict_types=1);

namespace MonkeysLegion\Apex\Tool;

use MonkeysLegion\Apex\DTO\Message;
use MonkeysLegion\Apex\DTO\ToolResult;
use MonkeysLegion\Apex\Enum\Role;
use MonkeysLegion\Apex\Guard\GuardPipeline;
use MonkeysLegion\Apex\Guard\Validator\PromptInjectionValidator;

/** @internal Converts tool data to bounded, screened tool-role messages. */
final class ToolOutput
{
    private const int MAX_BYTES = 100_000;
    private const string UNAVAILABLE = 'Tool output withheld by Apex.';

    private readonly GuardPipeline $guard;

    public function __construct()
    {
        $this->guard = GuardPipeline::create()->add(new PromptInjectionValidator());
    }

    public function message(ToolResult $result): Message
    {
        if (!$result->success) {
            return Message::tool('Tool execution failed.', $result->toolCallId);
        }

        try {
            $text = is_string($result->output) ? $result->output : json_encode(
                $result->output,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                64,
            );
        } catch (\Throwable) {
            $text = self::UNAVAILABLE;
        }

        return Message::tool($this->screen($text), $result->toolCallId);
    }

    /** @param list<Message> $messages @return list<Message> */
    public function screenHistory(array $messages): array
    {
        return array_map(function (Message $message): Message {
            if ($message->role !== Role::Tool) {
                return $message;
            }

            // Tool messages carry only the screened data and correlation ID.
            return new Message(Role::Tool, $this->screen($message->content), toolCallId: $message->toolCallId);
        }, $messages);
    }

    private function screen(string $text): string
    {
        if (strlen($text) > self::MAX_BYTES || !mb_check_encoding($text, 'UTF-8')) {
            return self::UNAVAILABLE;
        }

        // JSON serializes whitespace in string values as escape sequences. Scan
        // both the delivered text and a whitespace-normalized view of it.
        $normalized = str_replace(['\\n', '\\r', '\\t', '\\f'], ' ', $text);
        return $this->guard->passes($text) && ($normalized === $text || $this->guard->passes($normalized))
            ? $text : self::UNAVAILABLE;
    }
}
