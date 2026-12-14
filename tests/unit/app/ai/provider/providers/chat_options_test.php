<?php

namespace local_mxaimanager\unit\app\ai\provider\providers;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\completion_options;
use local_mxaimanager\app\ai\provider\providers\mistral;
use local_mxaimanager\app\ai\provider\providers\nebius;
use local_mxaimanager\app\ai\provider\providers\ollama;
use local_mxaimanager\app\ai\provider\providers\openai;
use local_mxaimanager\app\exceptions\provider_failure;
use local_mxaimanager\app\factory;
use PHPUnit\Framework\Attributes\DataProvider;

class chat_options_test extends \base_testcase
{
    public static function providers(): array
    {
        return [
            'openai' => [openai::class],
            'mistral' => [mistral::class],
            'nebius' => [nebius::class],
            'ollama' => [ollama::class],
        ];
    }

    #[DataProvider('providers')]
    public function test_options_are_per_provider_clone(string $class): void
    {
        $calls = new \ArrayObject();
        $curl = $this->createMock(\curl::class);
        $curl->method('post')->willReturnCallback(
            function ($url, $body, $options = []) use ($calls, $class) {
                $calls->append([$options, json_decode($body, true, 512, JSON_THROW_ON_ERROR)]);
                if ($class === ollama::class) {
                    return '{"message":{"content":"ok"},"prompt-eval-count":1,"eval-count":2}';
                }
                return '{"choices":[{"message":{"content":"ok"}}],"usage":{"prompt_tokens":1,"completion_tokens":2}}';
            }
        );
        $factory = $this->createMock(factory::class);
        $factory->method('curl')->willReturn($curl);
        $provider = new $class($factory, [
            'base_url' => 'https://example.com',
            'api_key' => 'key',
            'chat_model' => 'model',
            'max_tokens' => 80,
        ]);
        $configured = $provider->with_options(new completion_options(
            max_output_tokens: 100,
            timeout_seconds: 7,
            cache_key: 'safe-key',
            cache_retention: '24h',
        ));
        $this->assertNotSame($provider, $configured);
        $messages = [['role' => 'user', 'content' => 'Hello']];
        $configured->chat_completion($messages);
        $provider->chat_completion($messages);
        $configured->with_options(new completion_options())->chat_completion($messages);

        $this->assertSame(['CURLOPT_TIMEOUT' => 7], $calls[0][0]);
        $this->assertSame([], $calls[1][0]);
        $this->assertSame([], $calls[2][0]);
        [$first, $legacy, $reset] = [$calls[0][1], $calls[1][1], $calls[2][1]];
        if ($class === nebius::class) {
            $this->assertSame(80, $first['max_tokens']);
            $this->assertSame(80, $legacy['max_tokens']);
            $this->assertSame(80, $reset['max_tokens']);
            $smaller = $provider->with_options(new completion_options(max_output_tokens: 20))->chat_completion($messages);
            $this->assertSame(20, $smaller->get_request_json()['max_tokens']);
        } elseif ($class === ollama::class) {
            $this->assertSame(100, $first['options']['num_predict']);
            $this->assertArrayNotHasKey('options', $legacy);
            $this->assertArrayNotHasKey('options', $reset);
        } else {
            $key = $class === openai::class ? 'max_completion_tokens' : 'max_tokens';
            $this->assertSame(100, $first[$key]);
            $this->assertArrayNotHasKey($key, $legacy);
            $this->assertArrayNotHasKey($key, $reset);
        }
        if ($class === openai::class) {
            $this->assertSame('safe-key', $first['prompt_cache_key']);
            $this->assertSame('24h', $first['prompt_cache_retention']);
        } else {
            $this->assertArrayNotHasKey('prompt_cache_key', $first);
            $this->assertArrayNotHasKey('prompt_cache_retention', $first);
        }
        $this->assertArrayNotHasKey('prompt_cache_key', $legacy);
        $this->assertArrayNotHasKey('prompt_cache_retention', $reset);
    }

    #[DataProvider('providers')]
    public function test_classified_failure_is_not_wrapped(string $class): void
    {
        $curl = $this->createMock(\curl::class);
        $curl->method('post')->willReturn('{"error":{"message":"secret"}}');
        $curl->method('get_info')->willReturn(['http_code' => 503]);
        $factory = $this->createMock(factory::class);
        $factory->method('curl')->willReturn($curl);
        $provider = new $class($factory, [
            'base_url' => 'https://example.com',
            'api_key' => 'key',
            'chat_model' => 'model',
        ]);
        try {
            $provider->chat_completion([['role' => 'user', 'content' => 'Hello']]);
            $this->fail('Expected a classified provider failure');
        } catch (provider_failure $failure) {
            $this->assertSame('server_error', $failure->category);
            $this->assertStringNotContainsString('secret', $failure->getMessage());
        }
    }
}
