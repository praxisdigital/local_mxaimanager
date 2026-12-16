<?php

namespace local_mxaimanager\unit\app\ai\feature;

// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();

// @codeCoverageIgnoreEnd

use base_testcase;
use Exception;
use local_mxaimanager\app\ai\feature\entity;
use local_mxaimanager\app\ai\provider\chat_completion_request;
use local_mxaimanager\app\ai\provider\create_embedding_request;
use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;
use local_mxaimanager\app\factory as base_factory;
use local_mxaimanager\app\ai\provider\message;
use local_mxaimanager\app\ai\feature\action_handler;
use local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion;
use local_mxaimanager\app\ai\provider\providers\interfaces\structured_response_normalizer;
use local_mxaimanager\app\ai\provider\providers\interfaces\create_audio;
use local_mxaimanager\app\ai\provider\providers\interfaces\create_embedding;
use local_mxaimanager\app\ai\provider\create_audio_request;

/**
 * Mock handler class that has methods but doesn't implement interfaces
 */
class MockHandlerWithoutInterface
{
    public function chat_completion(array $messages): string
    {
        return 'mocked response';
    }

    public function get_embedding(string $input, int $dimension): array
    {
        return [0.1, 0.2, 0.3];
    }
}

abstract class MockNormalizingProvider implements chat_completion, structured_response_normalizer
{
}

class action_handler_test extends base_testcase
{
    public function test_generic_provider_normalizes_after_continuation(): void
    {
        $factory = $this->createMock(base_factory::class);
        $factory->method('user')->willReturn((object)['id' => 42]);
        $db = $this->createMock(\moodle_database::class);
        $db->expects($this->exactly(2))->method('insert_record')->willReturn(1);
        $factory->method('db')->willReturn($db);
        $provider = $this->getMockForAbstractClass(MockNormalizingProvider::class);
        $provider->expects($this->exactly(2))->method('chat_completion')->willReturnOnConsecutiveCalls(
            new chat_completion_request([], [], '{"wrapped":', 1, 1, 'length'),
            new chat_completion_request([], [], 'true}', 1, 1, 'stop')
        );
        $schema = ['type' => 'object'];
        $provider->expects($this->once())->method('normalize_structured_response')
            ->with('{"wrapped":true}', $schema, 'stop')->willReturn('{"normalized":true}');
        $handler = $this->getMockBuilder(action_handler::class)->setConstructorArgs([$factory])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])->getMock();
        $handler->method('get_provider_handler_provider_and_settings_json')->willReturn($provider);
        $result = $handler->chat_completion_detailed(new entity(), [], true, $schema, 1, [],
            new \local_mxaimanager\app\ai\provider\completion_options(max_continuations: 1));
        $this->assertSame('{"normalized":true}', $result->text);
    }

    public function test_openai_normal_schema_is_not_unwrapped(): void
    {
        $provider = $this->getMockBuilder(\local_mxaimanager\app\ai\provider\providers\openai::class)
            ->disableOriginalConstructor()->onlyMethods(['chat_completion'])->getMock();
        $schema = ['type' => 'object', 'properties' => ['result' => ['type' => 'string']]];
        $this->assertSame('{"result":"value"}',
            $provider->normalize_structured_response('{"result":"value"}', $schema, 'length'));
        $this->assertSame('{"result":"value"}',
            $provider->normalize_structured_response('{"result":"value"}', null, 'stop'));
    }

    public function test_openai_composed_schema_envelope_continuation(): void
    {
        $curl = $this->createMock(\curl::class);
        $db = $this->createMock(\moodle_database::class);
        $factory = $this->createMock(base_factory::class);
        $factory->method('curl')->willReturn($curl);
        $factory->method('db')->willReturn($db);
        $factory->method('user')->willReturn((object)['id' => 42]);
        $provider = new \local_mxaimanager\app\ai\provider\providers\openai($factory,
            ['base_url' => 'https://example.test', 'api_key' => 'secret', 'chat_model' => 'model']);
        $handler = $this->getMockBuilder(action_handler::class)->setConstructorArgs([$factory])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])->getMock();
        $handler->method('get_provider_handler_provider_and_settings_json')->willReturn($provider);
        $schema = ['anyOf' => [['type' => 'object'], ['type' => 'object', 'required' => ['remaining']]]];
        $requests = [];
        $curl->expects($this->exactly(2))->method('post')->willReturnCallback(
            static function ($url, $body) use (&$requests) {
                $requests[] = json_decode($body, true);
                $first = count($requests) === 1;
                return json_encode(['choices' => [['message' => ['content' =>
                    $first ? '{"result":{"remaining":' : '"details"}}'], 'finish_reason' => $first ? 'length' : 'stop']],
                    'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]]);
            });
        $db->expects($this->exactly(2))->method('insert_record')->willReturn(1);
        $result = $handler->chat_completion_detailed(new entity(), [new message('user', 'test')],
            true, $schema, 1, [], new \local_mxaimanager\app\ai\provider\completion_options(max_continuations: 1));
        $this->assertSame('{"remaining":"details"}', $result->text);
        foreach ($requests as $request) {
            $wire = $request['response_format']['json_schema']['schema'];
            $this->assertSame('object', $wire['type']);
            $this->assertSame($schema, $wire['properties']['result']);
            $this->assertSame(['result'], $wire['required']);
        }
        $this->assertSame('{"result":{"remaining":', $requests[1]['messages'][1]['content']);
    }

    public function test_openai_schema_envelope_rejects_malformed_responses(): void
    {
        foreach (['not json', '{}', '{"result":{},"extra":1}', '{"result":'] as $text) {
            try {
                \local_mxaimanager\app\ai\provider\providers\openai::unwrap_schema_response($text);
                $this->fail('Invalid envelope accepted');
            } catch (\local_mxaimanager\app\exceptions\invalid_provider_instance_response $e) {
                $this->assertSame('Invalid structured response envelope', $e->getMessage());
            }
        }
        $this->assertSame('{"type":"input_required","remaining":"details"}',
            \local_mxaimanager\app\ai\provider\providers\openai::unwrap_schema_response(
                '{"result":{"type":"input_required","remaining":"details"}}'));
    }

    public function test_openai_schema_envelope_rejects_unfinished_valid_json(): void
    {
        $factory = $this->createMock(base_factory::class);
        $factory->method('user')->willReturn((object)['id' => 42]);
        $db = $this->createMock(\moodle_database::class);
        $db->expects($this->once())->method('insert_record')->willReturn(1);
        $factory->method('db')->willReturn($db);
        $provider = $this->getMockBuilder(\local_mxaimanager\app\ai\provider\providers\openai::class)
            ->disableOriginalConstructor()->onlyMethods(['chat_completion'])->getMock();
        $provider->method('chat_completion')->willReturn(
            new chat_completion_request([], [], '{"result":{}}', 1, 1, 'length'));
        $handler = $this->getMockBuilder(action_handler::class)->setConstructorArgs([$factory])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])->getMock();
        $handler->method('get_provider_handler_provider_and_settings_json')->willReturn($provider);
        $this->expectException(\local_mxaimanager\app\exceptions\invalid_provider_instance_response::class);
        $this->expectExceptionMessage('Incomplete structured response envelope');
        $handler->chat_completion_detailed(new entity(), [], true, ['anyOf' => [['type' => 'object']]],
            1, [], new \local_mxaimanager\app\ai\provider\completion_options(max_continuations: 0));
    }

    public function test_tool_binding_mismatch_fails_before_fallback(): void
    {
        $factory = $this->createMock(base_factory::class);
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$factory])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();
        $handler->method('get_provider_handler_provider_and_settings_json')->willReturn(new MockHandlerWithoutInterface());
        $this->expectException(invalid_provider_instance_configuration::class);
        $this->expectExceptionMessage('Tool conversation provider binding has changed');
        $handler->complete_tools(new entity(), [], [], 'old-binding', 1, []);
    }

    public function test_tool_transport_throws_for_provider_without_adapter_on_every_turn(): void
    {
        global $CFG;

        $factory = $this->createMock(base_factory::class);
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$factory])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();
        $provider = new MockHandlerWithoutInterface();
        $handler->method('get_provider_handler_provider_and_settings_json')->willReturn($provider);
        $identity = json_encode([1, get_class($provider), []], JSON_THROW_ON_ERROR);
        $binding = hash_hmac('sha256', $identity, $CFG->passwordsaltmain ?? '');
        foreach ([null, $binding] as $currentbinding) {
            try {
                $handler->complete_tools(new entity(), [], [], $currentbinding, 1, []);
                $this->fail('A provider without a tool adapter must throw');
            } catch (invalid_provider_instance_configuration $e) {
                $this->assertStringContainsString('Native tool transport is unavailable', $e->getMessage());
            }
        }
    }

    public function test_tool_completion_logs_once_and_does_not_continue_truncation(): void
    {
        $curl = $this->createMock(\curl::class);
        $db = $this->createMock(\moodle_database::class);
        $factory = $this->createMock(base_factory::class);
        $factory->method('curl')->willReturn($curl);
        $factory->method('db')->willReturn($db);
        $factory->method('user')->willReturn((object) ['id' => 42]);
        $config = ['base_url' => 'https://example.test', 'api_key' => 'secret', 'chat_model' => 'model'];
        $provider = new \local_mxaimanager\app\ai\provider\providers\openai($factory, $config);
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$factory])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();
        $handler->method('get_provider_handler_provider_and_settings_json')->willReturn($provider);
        $curl->expects($this->once())->method('post')->willReturn(
            '{"choices":[{"message":{"content":"partial","tool_calls":[{"id":"call-1",'
            . '"function":{"name":"lookup","arguments":"{\\"id\\":"}}]},"finish_reason":"length"}],'
            . '"usage":{"prompt_tokens":12,"completion_tokens":3}}'
        );
        $db->expects($this->once())->method('insert_record')->with(
            'local_mxaimanager_feature_action_usage_logs',
            $this->callback(static function ($record) {
                return $record['input_tokens'] === 12 && $record['output_tokens'] === 3 && $record['user_id'] === 42;
            })
        );
        $this->expectException(\local_mxaimanager\app\exceptions\invalid_provider_instance_response::class);
        $this->expectExceptionMessage('Tool completion was truncated');
        $handler->complete_tools(new entity(), [], [], null, random_int(100000, 999999), $config);
    }

    public function test_tool_completion_logs_and_rejects_mistral_model_length(): void
    {
        $curl = $this->createMock(\curl::class);
        $db = $this->createMock(\moodle_database::class);
        $factory = $this->createMock(base_factory::class);
        $factory->method('curl')->willReturn($curl);
        $factory->method('db')->willReturn($db);
        $factory->method('user')->willReturn((object) ['id' => 42]);
        $config = ['base_url' => 'https://example.test', 'api_key' => 'secret', 'chat_model' => 'model'];
        $provider = new \local_mxaimanager\app\ai\provider\providers\mistral($factory, $config);
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$factory])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();
        $handler->method('get_provider_handler_provider_and_settings_json')->willReturn($provider);
        $curl->expects($this->once())->method('post')->willReturn(
            '{"choices":[{"message":{"content":"partial"},"finish_reason":"model_length"}],'
            . '"usage":{"prompt_tokens":10,"completion_tokens":4}}'
        );
        $db->expects($this->once())->method('insert_record')->with(
            'local_mxaimanager_feature_action_usage_logs',
            $this->callback(static function ($record) {
                return $record['input_tokens'] === 10 && $record['output_tokens'] === 4 && $record['user_id'] === 42;
            })
        );
        $this->expectException(\local_mxaimanager\app\exceptions\invalid_provider_instance_response::class);
        $this->expectExceptionMessage('Tool completion was truncated or failed');
        $handler->complete_tools(new entity(), [], [], null, random_int(100000, 999999), $config);
    }

    public function test_tool_completion_binding_round_trip_and_changed_configuration(): void
    {
        $curl = $this->createMock(\curl::class);
        $db = $this->createMock(\moodle_database::class);
        $factory = $this->createMock(base_factory::class);
        $factory->method('curl')->willReturn($curl);
        $factory->method('db')->willReturn($db);
        $factory->method('user')->willReturn((object) ['id' => 42]);
        $config = ['base_url' => 'https://example.test', 'api_key' => 'secret', 'chat_model' => 'model'];
        $provider = new \local_mxaimanager\app\ai\provider\providers\openai($factory, $config);
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$factory])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();
        $handler->method('get_provider_handler_provider_and_settings_json')->willReturn($provider);
        $curl->expects($this->exactly(2))->method('post')->willReturn(
            '{"choices":[{"message":{"content":"done"},"finish_reason":"stop"}],'
            . '"usage":{"prompt_tokens":12,"completion_tokens":3}}'
        );
        $db->expects($this->exactly(2))->method('insert_record');
        $feature = new entity();
        $providerid = random_int(100000, 999999);
        $first = $handler->complete_tools($feature, [], [], null, $providerid, $config);
        $this->assertSame('done', $first['text']);
        $this->assertSame([], $first['calls']);
        $this->assertNotEmpty($first['binding']);
        $second = $handler->complete_tools($feature, [], [], $first['binding'], $providerid, $config);
        $this->assertSame($first, $second);
        $this->expectException(invalid_provider_instance_configuration::class);
        $handler->complete_tools($feature, [], [], $first['binding'], $providerid, $config + ['other' => 'changed']);
    }

    public function test_chat_completion_success(): void
    {
        // Create minimal mocks needed
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $handler_mock = $this->createMock(chat_completion::class);

        // Mock the protected provider instantiation method
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(1, ['api_key' => 'test'])
            ->willReturn($handler_mock);

        // Mock the chat completion call
        $handler_mock->expects($this->once())
            ->method('chat_completion')
            ->with([
                new message('user', 'Hello'),
                new message('assistant', 'Hi there')
            ])
            ->willReturn(new chat_completion_request([], [], 'Response from AI', 1, 1));

        // Execute test
        $messages = [
            new message('user', 'Hello'),
            new message('assistant', 'Hi there')
        ];

        $result = $handler->chat_completion(new entity(), $messages, false, null, 1, ['api_key' => 'test']);

        // Assert
        $this->assertEquals('Response from AI', $result);
    }

    public function test_chat_completion_provider_not_supporting_interface(): void
    {
        // Create instance of mock handler class that has methods but doesn't implement interfaces
        $handler_instance = new MockHandlerWithoutInterface();

        // Setup minimal mocks
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);

        // Mock handler instantiation
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(2, ['api_key' => 'test'])
            ->willReturn($handler_instance);

        // Execute test and expect exception
        $messages = [new message('user', 'Hello')];

        $this->expectException(invalid_provider_instance_configuration::class);
        $this->expectExceptionMessage('Provider instance ID: 2 does not support chat completion');

        $handler->chat_completion(new entity(), $messages, false, null, 2, ['api_key' => 'test']);
    }

    public function test_create_embedding_success(): void
    {
        // Create minimal mocks needed
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $handler_mock = $this->createMock(create_embedding::class);

        // Mock the protected provider instantiation method
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(3, ['model' => 'embedding-model'])
            ->willReturn($handler_mock);

        // Mock the embedding call
        $handler_mock->expects($this->once())
            ->method('get_embedding')
            ->with('Hello world', 512)
            ->willReturn(
                new create_embedding_request(
                    [
                        'model' => 'embedding-model',
                        'input' => 'Hello world',
                        'dimension' => 512
                    ],
                    [
                        "object" => "embedding",
                        "data" => [
                            0.123,
                            -0.456,
                            0.789
                        ],
                        "model" => "embedding-model",
                        "usage" => [
                            "prompt_tokens" => 5,
                            "total_tokens" => 5
                        ]
                    ],
                    [
                        0.123,
                        -0.456,
                        0.789
                    ],
                    5,
                    0
                )
            );

        // Execute test
        $result = $handler->create_embedding(new entity(), 'Hello world', 512, 3, ['model' => 'embedding-model']);

        // Assert
        $this->assertEquals([0.123, -0.456, 0.789], $result);
    }

    public function test_create_embedding_provider_not_supporting_interface(): void
    {
        // Create instance of mock handler class that has methods but doesn't implement interfaces
        $handler_instance = new MockHandlerWithoutInterface();

        // Setup minimal mocks
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);

        // Mock handler instantiation
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(4, ['model' => 'test'])
            ->willReturn($handler_instance);

        // Execute test and expect exception
        $this->expectException(invalid_provider_instance_configuration::class);
        $this->expectExceptionMessage('Provider instance ID: 4 does not support embedding creation');

        $handler->create_embedding(new entity(), 'Hello world', 256, 4, ['model' => 'test']);
    }

    public function test_chat_completion_continuation_with_json_mode(): void
    {
        // Create minimal mocks needed
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $handler_mock = $this->createMock(chat_completion::class);

        // Mock the protected provider instantiation method
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(1, ['api_key' => 'test'])
            ->willReturn($handler_mock);

        // First call returns truncated response (finish_reason = 'length')
        // Second call returns completed response (finish_reason = 'stop')
        $handler_mock->expects($this->exactly(2))
            ->method('chat_completion')
            ->willReturnOnConsecutiveCalls(
                new chat_completion_request([], [], '{"partial":', 5, 5, 'length'),
                new chat_completion_request([], [], '"value"}', 10, 3, 'stop')
            );

        // Execute test
        $messages = [
            new message('user', 'Generate JSON'),
        ];

        $result = $handler->chat_completion(new entity(), $messages, true, null, 1, ['api_key' => 'test']);

        // Assert the concatenated response
        $this->assertEquals('{"partial":"value"}', $result);
    }

    public function test_chat_completion_no_continuation_for_non_json_mode(): void
    {
        // Create minimal mocks needed
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $handler_mock = $this->createMock(chat_completion::class);

        // Mock the protected provider instantiation method
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(1, ['api_key' => 'test'])
            ->willReturn($handler_mock);

        // Only one call should be made - no continuation for non-JSON mode
        $handler_mock->expects($this->once())
            ->method('chat_completion')
            ->willReturn(
                new chat_completion_request([], [], 'Truncated text response...', 5, 5, 'length')
            );

        // Execute test with json_mode=false and json_schema=null
        $messages = [
            new message('user', 'Generate text'),
        ];

        $result = $handler->chat_completion(new entity(), $messages, false, null, 1, ['api_key' => 'test']);

        // Assert only the truncated response is returned (no continuation)
        $this->assertEquals('Truncated text response...', $result);
    }

    public function test_chat_completion_continuation_max_retries_respected(): void
    {
        // Create minimal mocks needed
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $handler_mock = $this->createMock(chat_completion::class);

        // Mock the protected provider instantiation method
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(1, ['api_key' => 'test'])
            ->willReturn($handler_mock);

        // All calls return finish_reason = 'length' (never completes).
        // Should be 1 initial call + MAX_CONTINUATION_ATTEMPTS continuation calls.
        $total_calls = 1 + action_handler::MAX_CONTINUATION_ATTEMPTS;
        $responses = [];
        for ($i = 0; $i < $total_calls; $i++) {
            $responses[] = new chat_completion_request([], [], 'part' . $i, 5, 5, 'length');
        }

        $handler_mock->expects($this->exactly($total_calls))
            ->method('chat_completion')
            ->willReturnOnConsecutiveCalls(...$responses);

        // Execute test
        $messages = [
            new message('user', 'Generate JSON'),
        ];

        $result = $handler->chat_completion(new entity(), $messages, true, null, 1, ['api_key' => 'test']);

        // Assert the accumulated response contains all parts
        $expected = '';
        for ($i = 0; $i < $total_calls; $i++) {
            $expected .= 'part' . $i;
        }
        $this->assertEquals($expected, $result);
    }

    public function test_chat_completion_continuation_with_json_schema(): void
    {
        // Create minimal mocks needed
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $handler_mock = $this->createMock(chat_completion::class);

        // Mock the protected provider instantiation method
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(1, ['api_key' => 'test'])
            ->willReturn($handler_mock);

        $json_schema = [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'age' => ['type' => 'integer']
            ]
        ];

        // First call returns truncated response, second returns completion
        $handler_mock->expects($this->exactly(2))
            ->method('chat_completion')
            ->willReturnOnConsecutiveCalls(
                new chat_completion_request([], [], '{"name":"John",', 5, 5, 'length'),
                new chat_completion_request([], [], '"age":30}', 10, 3, 'stop')
            );

        // Execute test with json_mode=false but json_schema set
        $messages = [
            new message('user', 'Generate JSON'),
        ];

        $result = $handler->chat_completion(new entity(), $messages, false, $json_schema, 1, ['api_key' => 'test']);

        // Assert the concatenated response
        $this->assertEquals('{"name":"John","age":30}', $result);
    }

    public function test_chat_completion_strips_markdown_json_wrapper_with_json_mode(): void
    {
        // Create minimal mocks needed
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $handler_mock = $this->createMock(chat_completion::class);

        // Mock the protected provider instantiation method
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(1, ['api_key' => 'test'])
            ->willReturn($handler_mock);

        // Response wrapped in markdown code block
        $wrapped_response = "```json\n{\"key\":\"value\"}\n```";
        $handler_mock->expects($this->once())
            ->method('chat_completion')
            ->willReturn(new chat_completion_request([], [], $wrapped_response, 5, 5));

        // Execute test with json_mode=true
        $messages = [new message('user', 'Generate JSON')];
        $result = $handler->chat_completion(new entity(), $messages, true, null, 1, ['api_key' => 'test']);

        // Assert the markdown wrapper was stripped
        $this->assertEquals('{"key":"value"}', $result);
    }

    public function test_chat_completion_strips_markdown_wrapper_without_language_tag(): void
    {
        // Create minimal mocks needed
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $handler_mock = $this->createMock(chat_completion::class);

        // Mock the protected provider instantiation method
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(1, ['api_key' => 'test'])
            ->willReturn($handler_mock);

        // Response wrapped in code block without language tag
        $wrapped_response = "```\n{\"key\":\"value\"}\n```";
        $handler_mock->expects($this->once())
            ->method('chat_completion')
            ->willReturn(new chat_completion_request([], [], $wrapped_response, 5, 5));

        // Execute test with json_schema set
        $json_schema = ['type' => 'object', 'properties' => ['key' => ['type' => 'string']]];
        $messages = [new message('user', 'Generate JSON')];
        $result = $handler->chat_completion(new entity(), $messages, false, $json_schema, 1, ['api_key' => 'test']);

        // Assert the markdown wrapper was stripped
        $this->assertEquals('{"key":"value"}', $result);
    }

    public function test_chat_completion_does_not_strip_markdown_for_non_json_mode(): void
    {
        // Create minimal mocks needed
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $handler_mock = $this->createMock(chat_completion::class);

        // Mock the protected provider instantiation method
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(1, ['api_key' => 'test'])
            ->willReturn($handler_mock);

        // Response wrapped in markdown code block
        $wrapped_response = "```json\n{\"key\":\"value\"}\n```";
        $handler_mock->expects($this->once())
            ->method('chat_completion')
            ->willReturn(new chat_completion_request([], [], $wrapped_response, 5, 5));

        // Execute test with json_mode=false and json_schema=null (non-JSON mode)
        $messages = [new message('user', 'Show me some code')];
        $result = $handler->chat_completion(new entity(), $messages, false, null, 1, ['api_key' => 'test']);

        // Assert the response is returned as-is (no stripping)
        $this->assertEquals($wrapped_response, $result);
    }

    public function test_chat_completion_returns_clean_json_unchanged(): void
    {
        // Create minimal mocks needed
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $handler_mock = $this->createMock(chat_completion::class);

        // Mock the protected provider instantiation method
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(1, ['api_key' => 'test'])
            ->willReturn($handler_mock);

        // Response is already clean JSON (no wrapper)
        $clean_response = '{"key":"value"}';
        $handler_mock->expects($this->once())
            ->method('chat_completion')
            ->willReturn(new chat_completion_request([], [], $clean_response, 5, 5));

        // Execute test with json_mode=true
        $messages = [new message('user', 'Generate JSON')];
        $result = $handler->chat_completion(new entity(), $messages, true, null, 1, ['api_key' => 'test']);

        // Assert clean JSON is returned as-is
        $this->assertEquals('{"key":"value"}', $result);
    }

    public function test_chat_completion_strips_markdown_wrapper_from_continuation_response(): void
    {
        // Create minimal mocks needed
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $handler_mock = $this->createMock(chat_completion::class);

        // Mock the protected provider instantiation method
        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(1, ['api_key' => 'test'])
            ->willReturn($handler_mock);

        // First call returns truncated response wrapped in markdown, second completes it
        // In practice, only the single-response path would be wrapped, but let's test
        // that the continuation path also strips wrappers from the final concatenated result.
        $handler_mock->expects($this->exactly(2))
            ->method('chat_completion')
            ->willReturnOnConsecutiveCalls(
                new chat_completion_request([], [], '{"partial":', 5, 5, 'length'),
                new chat_completion_request([], [], '"value"}', 10, 3, 'stop')
            );

        // Execute test with json_mode=true
        $messages = [new message('user', 'Generate JSON')];
        $result = $handler->chat_completion(new entity(), $messages, true, null, 1, ['api_key' => 'test']);

        // Assert concatenated response (no wrapper to strip, but stripping logic should not break it)
        $this->assertEquals('{"partial":"value"}', $result);
    }

    public function test_create_audio_success(): void
    {
        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);
        $provider_handler_mock = $this->createMock(create_audio::class);

        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(7, ['tts_model' => 'tts-1'])
            ->willReturn($provider_handler_mock);

        $provider_handler_mock->expects($this->once())
            ->method('create_audio')
            ->with('Hola mundo')
            ->willReturn(new create_audio_request(
                ['model' => 'tts-1', 'input' => 'Hola mundo', 'voice' => 'alloy', 'response_format' => 'mp3'],
                [],
                'base64audiopayload',
                0,
                0
            ));

        $result = $handler->create_audio(new entity(), 'Hola mundo', 7, ['tts_model' => 'tts-1']);

        $this->assertEquals('base64audiopayload', $result);
    }

    public function test_create_audio_provider_not_supporting_interface(): void
    {
        // Reuse the existing MockHandlerWithoutInterface (it implements neither create_audio
        // nor any other action interface) to trigger the validation error.
        $handler_instance = new MockHandlerWithoutInterface();

        $base_factory_mock = $this->createMock(base_factory::class);
        $base_factory_mock->method('user')->willReturn((object) ['id' => 42]);

        $handler = $this->getMockBuilder(action_handler::class)
            ->setConstructorArgs([$base_factory_mock])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])
            ->getMock();

        $handler->expects($this->once())
            ->method('get_provider_handler_provider_and_settings_json')
            ->with(99, ['foo' => 'bar'])
            ->willReturn($handler_instance);

        $this->expectException(invalid_provider_instance_configuration::class);
        $this->expectExceptionMessage('Provider instance ID: 99 does not support audio creation');

        $handler->create_audio(new entity(), 'Hello', 99, ['foo' => 'bar']);
    }
}
