<?php

namespace local_mxaimanager\app\ai\provider;

defined('MOODLE_INTERNAL') || die();

/** Token counts reported for a completion; null means the count is unknown. */
final class completion_usage
{
    public function __construct(
        public readonly ?int $input_tokens,
        public readonly ?int $output_tokens,
        public readonly ?int $cached_input_tokens,
        public readonly ?int $reasoning_tokens,
    ) {
    }

    public static function from_request(chat_completion_request $request): self
    {
        $response = $request->get_response_json();
        $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];
        $promptdetails = is_array($usage['prompt_tokens_details'] ?? null) ? $usage['prompt_tokens_details'] : [];
        $inputdetails = is_array($usage['input_tokens_details'] ?? null) ? $usage['input_tokens_details'] : [];
        $completiondetails = is_array($usage['completion_tokens_details'] ?? null) ? $usage['completion_tokens_details'] : [];
        $outputdetails = is_array($usage['output_tokens_details'] ?? null) ? $usage['output_tokens_details'] : [];

        return new self(
            self::count($usage['prompt_tokens'] ?? null, $usage['input_tokens'] ?? null,
                $response['prompt_eval_count'] ?? null, $request->get_input_tokens() ?: null),
            self::count($usage['completion_tokens'] ?? null, $usage['output_tokens'] ?? null,
                $response['eval_count'] ?? null, $request->get_output_tokens() ?: null),
            self::count($promptdetails['cached_tokens'] ?? null, $inputdetails['cached_tokens'] ?? null),
            self::count($completiondetails['reasoning_tokens'] ?? null, $outputdetails['reasoning_tokens'] ?? null),
        );
    }

    /** Sum only counts known for both completions. */
    public function plus(self $next): self
    {
        return new self(
            self::sum($this->input_tokens, $next->input_tokens),
            self::sum($this->output_tokens, $next->output_tokens),
            self::sum($this->cached_input_tokens, $next->cached_input_tokens),
            self::sum($this->reasoning_tokens, $next->reasoning_tokens),
        );
    }

    private static function count(mixed ...$values): ?int
    {
        foreach ($values as $value) {
            if (is_int($value) && $value >= 0) {
                return $value;
            }
        }
        return null;
    }

    private static function sum(?int $left, ?int $right): ?int
    {
        return $left === null || $right === null ? null : $left + $right;
    }
}
