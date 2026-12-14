<?php

namespace local_mxaimanager\app\ai\provider;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\providers\mistral;
use local_mxaimanager\app\ai\provider\providers\interfaces\configurable_chat;
use local_mxaimanager\app\ai\provider\providers\nebius;
use local_mxaimanager\app\ai\provider\providers\ollama;
use local_mxaimanager\app\ai\provider\providers\openai;
use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;

/** Capabilities of the built-in completion transports. */
final class completion_capabilities
{
    private function __construct(
        public readonly bool $tools,
        public readonly bool $parallel_tool_calls,
        public readonly bool $cache_key,
        public readonly bool $cache_retention,
        public readonly bool $timeout_seconds,
        public readonly bool $max_output_tokens,
    ) {
    }

    public static function for_provider(object $provider): self
    {
        $openai = $provider instanceof openai;
        $parallel = $openai || $provider instanceof mistral;
        $supported = $parallel || $provider instanceof nebius || $provider instanceof ollama;
        $configurable = $provider instanceof configurable_chat;
        return new self($supported, $parallel, $openai, $openai, $configurable, $configurable);
    }

    public function validate(completion_options $options, bool $tools): void
    {
        if ($tools && !$this->tools) {
            throw new invalid_provider_instance_configuration('Provider does not support tools');
        }
        if ($options->parallel_tool_calls && (!$tools || !$this->parallel_tool_calls)) {
            throw new invalid_provider_instance_configuration('Parallel tool calls are not supported');
        }
        foreach (['cache_key', 'cache_retention', 'timeout_seconds', 'max_output_tokens'] as $name) {
            if ($options->$name !== null && !$this->$name) {
                throw new invalid_provider_instance_configuration("Provider does not support $name");
            }
        }
    }
}
