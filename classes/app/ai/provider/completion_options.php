<?php

namespace local_mxaimanager\app\ai\provider;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;

/** Options for a single completion and its tool continuations. */
final class completion_options
{
    public function __construct(
        public readonly int $max_continuations = 10,
        public readonly ?int $max_output_tokens = null,
        public readonly ?int $timeout_seconds = null,
        public readonly ?string $cache_key = null,
        public readonly ?string $cache_retention = null,
        public readonly bool $parallel_tool_calls = false,
        public readonly ?\Closure $on_request = null,
    ) {
        if ($max_continuations < 0 || $max_continuations > 10) {
            throw new invalid_provider_instance_configuration('max_continuations must be between 0 and 10');
        }
        if ($max_output_tokens !== null && $max_output_tokens < 1) {
            throw new invalid_provider_instance_configuration('max_output_tokens must be positive');
        }
        if ($timeout_seconds !== null && $timeout_seconds < 1) {
            throw new invalid_provider_instance_configuration('timeout_seconds must be positive');
        }
        // Restrict cache keys to safe, non-sensitive identifiers, within OpenAI's 64-character limit.
        if ($cache_key !== null && !preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/D', $cache_key)) {
            throw new invalid_provider_instance_configuration('Invalid cache_key');
        }
        if ($cache_retention !== null && !in_array($cache_retention, ['in-memory', '24h'], true)) {
            throw new invalid_provider_instance_configuration('Invalid cache_retention');
        }
    }
}
