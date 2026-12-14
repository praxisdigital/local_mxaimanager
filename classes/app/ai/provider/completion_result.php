<?php

namespace local_mxaimanager\app\ai\provider;

defined('MOODLE_INTERNAL') || die();

/** Result of one logical completion, including any JSON continuation requests. */
final class completion_result
{
    public function __construct(
        public readonly string $text,
        public readonly completion_usage $usage,
        public readonly string $finish_reason,
        public readonly int $duration_ms,
        public readonly int $request_count,
        public readonly ?tool_chat_turn $turn = null,
    ) {
    }
}
