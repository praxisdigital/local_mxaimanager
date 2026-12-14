<?php

namespace local_mxaimanager\unit\app\ai\provider;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\chat_completion_request;
use local_mxaimanager\app\ai\provider\completion_usage;

final class completion_usage_test extends \base_testcase
{
    public function test_reported_usage_and_explicit_zero(): void
    {
        $request = new chat_completion_request([], ['usage' => [
            'prompt_tokens' => 0,
            'completion_tokens' => 9,
            'prompt_tokens_details' => ['cached_tokens' => 0],
            'completion_tokens_details' => ['reasoning_tokens' => 4],
        ]], '', 22, 33);
        $usage = completion_usage::from_request($request);
        $this->assertSame(0, $usage->input_tokens);
        $this->assertSame(9, $usage->output_tokens);
        $this->assertSame(0, $usage->cached_input_tokens);
        $this->assertSame(4, $usage->reasoning_tokens);
    }

    public function test_alternative_and_ollama_fields(): void
    {
        $request = new chat_completion_request([], ['usage' => [
            'input_tokens' => 8, 'output_tokens' => 2,
            'input_tokens_details' => ['cached_tokens' => 3],
            'output_tokens_details' => ['reasoning_tokens' => 1],
        ]], '', 0, 0);
        $usage = completion_usage::from_request($request);
        $this->assertSame([8, 2, 3, 1], [
            $usage->input_tokens, $usage->output_tokens, $usage->cached_input_tokens, $usage->reasoning_tokens,
        ]);

        $ollama = completion_usage::from_request(new chat_completion_request(
            [], ['prompt_eval_count' => 0, 'eval_count' => 5], '', 0, 5
        ));
        $this->assertSame(0, $ollama->input_tokens);
        $this->assertSame(5, $ollama->output_tokens);
        $this->assertNull($ollama->cached_input_tokens);
        $this->assertNull($ollama->reasoning_tokens);
    }

    public function test_missing_invalid_and_fallback_counts(): void
    {
        $usage = completion_usage::from_request(new chat_completion_request(
            [], ['usage' => ['prompt_tokens' => -1, 'completion_tokens' => '0']], '', 7, 0
        ));
        $this->assertSame(7, $usage->input_tokens);
        $this->assertNull($usage->output_tokens);
        $this->assertNull($usage->cached_input_tokens);
        $this->assertNull($usage->reasoning_tokens);
    }

    public function test_plus_propagates_unknown_counts(): void
    {
        $first = new completion_usage(0, 4, null, 2);
        $second = new completion_usage(3, null, 1, 0);
        $sum = $first->plus($second);
        $this->assertSame(3, $sum->input_tokens);
        $this->assertNull($sum->output_tokens);
        $this->assertNull($sum->cached_input_tokens);
        $this->assertSame(2, $sum->reasoning_tokens);
        $this->assertSame(4, $first->output_tokens);
    }
}
