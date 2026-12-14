<?php

namespace local_mxaimanager\unit\app\ai\provider\providers;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\providers\mistral;
use local_mxaimanager\app\ai\provider\providers\nebius;
use local_mxaimanager\app\ai\provider\providers\ollama;
use local_mxaimanager\app\ai\provider\providers\openai;
use local_mxaimanager\app\exceptions\invalid_provider_instance_response;
use local_mxaimanager\app\factory;
use PHPUnit\Framework\Attributes\DataProvider;

class provider_error_safety_test extends \base_testcase
{
    public static function operations(): array
    {
        return [
            'openai chat' => [openai::class, 'chat'],
            'mistral chat' => [mistral::class, 'chat'],
            'nebius chat' => [nebius::class, 'chat'],
            'ollama chat' => [ollama::class, 'chat'],
            'openai embedding' => [openai::class, 'embedding'],
            'mistral embedding' => [mistral::class, 'embedding'],
            'nebius embedding' => [nebius::class, 'embedding'],
            'ollama embedding' => [ollama::class, 'embedding'],
            'openai image' => [openai::class, 'image'],
            'openai transcription' => [openai::class, 'transcription'],
            'mistral transcription' => [mistral::class, 'transcription'],
            'openai audio' => [openai::class, 'audio'],
        ];
    }

    #[DataProvider('operations')]
    public function test_provider_response_and_transport_exceptions_are_not_exposed(string $class, string $operation): void
    {
        foreach (['response', 'exception'] as $failure) {
            $curl = $this->createMock(\curl::class);
            if ($failure === 'response') {
                $curl->method('post')->willReturn('{"error":{"message":"secret-payload"}}');
            } else {
                $curl->method('post')->willThrowException(new \RuntimeException('secret-payload'));
            }
            $factory = $this->createMock(factory::class);
            $factory->method('curl')->willReturn($curl);
            $provider = new $class($factory, [
                'base_url' => 'https://example.com',
                'api_key' => 'secret-key',
                'chat_model' => 'model',
                'embedding_model' => 'model',
                'image_model' => 'model',
                'transcription_model' => 'model',
                'tts_model' => 'model',
            ]);

            try {
                match ($operation) {
                    'chat' => $provider->chat_completion([['role' => 'user', 'content' => 'hello']]),
                    'embedding' => $provider->get_embedding('hello', null),
                    'image' => $provider->create_image('hello', true),
                    'transcription' => $provider->create_transcription(__FILE__),
                    'audio' => $provider->create_audio('hello'),
                };
                $this->fail('Expected an invalid provider response');
            } catch (invalid_provider_instance_response $exception) {
                $this->assertStringNotContainsString('secret-payload', (string) $exception);
                $this->assertStringNotContainsString('secret-key', (string) $exception);
                $this->assertNull($exception->getPrevious());
            }
        }
    }
}
