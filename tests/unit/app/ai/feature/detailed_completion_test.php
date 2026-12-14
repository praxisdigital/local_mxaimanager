<?php

namespace local_mxaimanager\unit\app\ai\feature;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\feature\action_handler;
use local_mxaimanager\app\ai\feature\entity;
use local_mxaimanager\app\ai\provider\chat_completion_request;
use local_mxaimanager\app\ai\provider\completion_options;
use local_mxaimanager\app\ai\provider\completion_result;
use local_mxaimanager\app\ai\provider\completion_usage;
use local_mxaimanager\app\ai\provider\message;
use local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion;
use local_mxaimanager\app\ai\provider\providers\openai;
use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;
use local_mxaimanager\app\factory as base_factory;

final class detailed_completion_test extends \base_testcase
{
    private function handler_for(chat_completion $provider, int $expectedlogs, ?\curl $curl = null): action_handler
    {
        $db = $this->createMock(\moodle_database::class);
        $db->expects($this->exactly($expectedlogs))->method('insert_record');
        $factory = $this->createMock(base_factory::class);
        $factory->method('db')->willReturn($db);
        $factory->method('user')->willReturn((object) ['id' => 42]);
        if ($curl !== null) {
            $factory->method('curl')->willReturn($curl);
        }
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$factory])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();
        $handler->method('get_provider_handler_provider_and_settings_json')->willReturn($provider);
        return $handler;
    }

    private function request(string $text, string $finish, int $input, int $output, int $cached, int $reasoning): chat_completion_request
    {
        return new chat_completion_request([], ['usage' => [
            'prompt_tokens' => $input,
            'completion_tokens' => $output,
            'prompt_tokens_details' => ['cached_tokens' => $cached],
            'completion_tokens_details' => ['reasoning_tokens' => $reasoning],
        ]], $text, $input, $output, $finish);
    }

    public function test_zero_continuations_retains_truncation_and_usage(): void
    {
        // This provider implements only the original chat_completion interface.
        $provider = $this->createMock(chat_completion::class);
        $provider->expects($this->once())->method('chat_completion')
            ->willReturn($this->request('{"part":', 'length', 10, 4, 3, 2));
        $result = $this->handler_for($provider, 1)->chat_completion_detailed(
            new entity(), [new message('user', 'JSON')], true, null, 1, [], new completion_options(max_continuations: 0)
        );

        $this->assertInstanceOf(completion_result::class, $result);
        $this->assertSame('{"part":', $result->text);
        $this->assertSame('length', $result->finish_reason);
        $this->assertSame(1, $result->request_count);
        $this->assertSame([10, 4, 3, 2], [
            $result->usage->input_tokens, $result->usage->output_tokens,
            $result->usage->cached_input_tokens, $result->usage->reasoning_tokens,
        ]);
        $this->assertGreaterThanOrEqual(0, $result->duration_ms);
    }

    public function test_one_continuation_sums_usage_and_retains_last_finish_reason(): void
    {
        $provider = $this->createMock(chat_completion::class);
        $provider->expects($this->exactly(2))->method('chat_completion')->willReturnOnConsecutiveCalls(
            $this->request('{"part":', 'length', 10, 4, 3, 2),
            $this->request('"unfinished', 'length', 12, 6, 5, 1)
        );
        $result = $this->handler_for($provider, 2)->chat_completion_detailed(
            new entity(), [new message('user', 'JSON')], true, null, 1, [], new completion_options(max_continuations: 1)
        );

        $this->assertSame('{"part":"unfinished', $result->text);
        $this->assertSame('length', $result->finish_reason);
        $this->assertSame(2, $result->request_count);
        $this->assertSame([22, 10, 8, 3], [
            $result->usage->input_tokens, $result->usage->output_tokens,
            $result->usage->cached_input_tokens, $result->usage->reasoning_tokens,
        ]);
        $this->assertGreaterThanOrEqual(0, $result->duration_ms);
    }

    public function test_default_allows_ten_continuations(): void
    {
        $provider = $this->createMock(chat_completion::class);
        $provider->expects($this->exactly(11))->method('chat_completion')
            ->willReturn($this->request('x', 'length', 1, 2, 0, 1));
        $result = $this->handler_for($provider, 11)->chat_completion_detailed(
            new entity(), [new message('user', 'JSON')], true, null, 1, [], new completion_options()
        );

        $this->assertSame(str_repeat('x', 11), $result->text);
        $this->assertSame('length', $result->finish_reason);
        $this->assertSame(11, $result->request_count);
        $this->assertSame([11, 22, 0, 11], [
            $result->usage->input_tokens, $result->usage->output_tokens,
            $result->usage->cached_input_tokens, $result->usage->reasoning_tokens,
        ]);
    }

    public function test_completed_continuation_reports_final_finish_reason(): void
    {
        $provider = $this->createMock(chat_completion::class);
        $provider->expects($this->exactly(2))->method('chat_completion')->willReturnOnConsecutiveCalls(
            $this->request('{"value":', 'length', 4, 2, 1, 0),
            $this->request('1}', 'stop', 5, 1, 2, 0)
        );
        $result = $this->handler_for($provider, 2)->chat_completion_detailed(
            new entity(), [new message('user', 'JSON')], true, null, 1, [], new completion_options(max_continuations: 1)
        );

        $this->assertSame('{"value":1}', $result->text);
        $this->assertSame('stop', $result->finish_reason);
        $this->assertSame(2, $result->request_count);
    }

    public function test_unsupported_provider_option_fails_before_request(): void
    {
        $provider = $this->createMock(chat_completion::class);
        $provider->expects($this->never())->method('chat_completion');
        $handler = $this->handler_for($provider, 0);

        $this->expectException(invalid_provider_instance_configuration::class);
        $handler->chat_completion_detailed(
            new entity(), [new message('user', 'Hello')], false, null, 1, [],
            new completion_options(max_output_tokens: 100)
        );
    }

    public function test_observer_wraps_each_continuation_with_its_own_usage(): void
    {
        $events = [];
        $provider = $this->createMock(chat_completion::class);
        $requests = [
            $this->request('{"value":', 'length', 4, 2, 1, 0),
            $this->request('1}', 'stop', 5, 1, 2, 0),
        ];
        $provider->expects($this->exactly(2))->method('chat_completion')->willReturnCallback(
            function () use (&$events, &$requests) {
                $events[] = 'request';
                return array_shift($requests);
            }
        );
        $observer = function (bool $continuation) use (&$events): \Closure {
            $events[] = $continuation ? 'continuation' : 'start';
            return function (?completion_usage $usage) use (&$events): void {
                $events[] = $usage?->input_tokens;
            };
        };
        $result = $this->handler_for($provider, 2)->chat_completion_detailed(
            new entity(), [], true, null, 1, [], new completion_options(on_request: $observer)
        );
        $this->assertSame('{"value":1}', $result->text);
        $this->assertSame(['start', 'request', 4, 'continuation', 'request', 5], $events);
    }

    public function test_observer_finishes_failed_continuation_without_masking_error(): void
    {
        $events = [];
        $provider = $this->createMock(chat_completion::class);
        $calls = 0;
        $provider->expects($this->exactly(2))->method('chat_completion')->willReturnCallback(
            function () use (&$calls) {
                if ($calls++ === 0) {
                    return $this->request('{', 'length', 4, 2, 0, 0);
                }
                throw new \RuntimeException('provider failed');
            }
        );
        $observer = function (bool $continuation) use (&$events): \Closure {
            $events[] = $continuation;
            return function (?completion_usage $usage) use (&$events): void {
                $events[] = $usage?->input_tokens;
                throw new \RuntimeException('observer failed');
            };
        };
        try {
            $this->handler_for($provider, 1)->chat_completion_detailed(
                new entity(), [], true, null, 1, [], new completion_options(on_request: $observer)
            );
            $this->fail('Expected provider failure');
        } catch (\RuntimeException $error) {
            $this->assertSame('provider failed', $error->getMessage());
        }
        $this->assertSame([false, 4, true, null], $events);
    }

    public function test_observer_counts_each_growing_logical_input_even_on_failure(): void
    {
        $inputs = [];
        $provider = $this->createMock(chat_completion::class);
        $calls = 0;
        $provider->method('chat_completion')->willReturnCallback(function () use (&$calls) {
            if ($calls++ === 0) {
                return $this->request('{', 'length', 1, 1, 0, 0);
            }
            throw new \RuntimeException('failed');
        });
        $observer = function (bool $continuation, ?int $bytes = null) use (&$inputs): void {
            $inputs[] = [$continuation, $bytes];
        };
        $messages = [new message('user', 'å')];
        $schema = ['type' => 'object'];
        try {
            $this->handler_for($provider, 1)->chat_completion_detailed(
                new entity(), $messages, true, $schema, 1, [], new completion_options(on_request: $observer)
            );
            $this->fail('Expected provider failure');
        } catch (\RuntimeException $error) {
            $this->assertSame('failed', $error->getMessage());
        }
        $initial = ['messages' => [['content' => 'å', 'role' => 'user']], 'response_schema' => $schema];
        $expected = strlen(json_encode($initial, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        $this->assertSame([false, $expected], $inputs[0]);
        $initial['messages'][] = ['content' => '{', 'role' => 'assistant'];
        $initial['messages'][] = ['content' =>
            'Continue exactly from where you left off. Output ONLY the remaining part of the JSON. '
            . 'Do not repeat any previous content, do not add explanations, and do not start a new JSON object.',
            'role' => 'user'];
        $continued = strlen(json_encode($initial, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        $this->assertSame([true, $continued], $inputs[1]);
    }

    public function test_observer_start_failure_does_not_prevent_request(): void
    {
        $provider = $this->createMock(chat_completion::class);
        $provider->expects($this->once())->method('chat_completion')->willReturn(
            $this->request('ok', 'stop', 1, 1, 0, 0)
        );
        $result = $this->handler_for($provider, 1)->chat_completion_detailed(
            new entity(), [], false, null, 1, [], new completion_options(on_request: function () {
                throw new \RuntimeException('observer failed');
            })
        );
        $this->assertSame('ok', $result->text);
    }

    public function test_native_tool_request_is_observed(): void
    {
        $events = [];
        $curl = $this->createMock(\curl::class);
        $curl->expects($this->once())->method('post')->willReturnCallback(function () use (&$events) {
            $events[] = 'request';
            return '{"choices":[{"message":{"content":"done"},"finish_reason":"stop"}],'
                . '"usage":{"prompt_tokens":7,"completion_tokens":2}}';
        });
        $curl->method('get_info')->willReturn(['http_code' => 200]);
        $provider = $this->createMock(openai::class);
        $observer = function (bool $continuation, ?int $bytes = null) use (&$events): \Closure {
            $events[] = $continuation;
            $events[] = $bytes;
            return function (?completion_usage $usage) use (&$events): void {
                $events[] = $usage?->input_tokens;
            };
        };
        $result = $this->handler_for($provider, 1, $curl)->complete_tools_detailed(
            new entity(), [], [], null, 1,
            ['base_url' => 'https://example.test', 'chat_model' => 'test'],
            new completion_options(on_request: $observer)
        );
        $this->assertSame('done', $result->text);
        $this->assertSame([false, strlen('{"messages":[]}'), 'request', 7], $events);
    }

    public function test_observer_is_not_passed_to_configurable_provider(): void
    {
        $provider = $this->createMock(openai::class);
        $provider->expects($this->once())->method('with_options')->with(
            $this->callback(function (completion_options $options): bool {
                return $options->max_output_tokens === 42 && $options->on_request === null;
            })
        )->willReturn($provider);
        $provider->expects($this->once())->method('chat_completion')->willReturn(
            $this->request('ok', 'stop', 1, 1, 0, 0)
        );
        $result = $this->handler_for($provider, 1)->chat_completion_detailed(
            new entity(), [], false, null, 1, [],
            new completion_options(max_output_tokens: 42, on_request: fn(bool $continuation) => null)
        );
        $this->assertSame('ok', $result->text);
    }
}
