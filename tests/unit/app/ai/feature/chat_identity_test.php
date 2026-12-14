<?php

namespace local_mxaimanager\unit\app\ai\feature;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\feature\handler;
use local_mxaimanager\app\ai\feature\entity;
use local_mxaimanager\app\ai\feature\provider_resolver;
use local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion;
use local_mxaimanager\app\factory as base_factory;

final class chat_identity_test extends \base_testcase
{
    private function identity(string $class, array $config): ?array
    {
        $base = $this->createMock(base_factory::class);
        $ai = $this->createMock(\local_mxaimanager\app\ai\factory::class);
        $features = $this->createMock(\local_mxaimanager\app\ai\feature\factory::class);
        $providers = $this->createMock(\local_mxaimanager\app\ai\provider\factory::class);
        $repository = $this->createMock(\local_mxaimanager\app\ai\provider\repository::class);
        $resolver = $this->createMock(provider_resolver::class);
        $provider = $this->createMock(\local_mxaimanager\app\ai\provider\entity::class);
        $base->method('ai')->willReturn($ai);
        $ai->method('feature')->willReturn($features);
        $ai->method('provider')->willReturn($providers);
        $features->method('provider_resolver')->willReturn($resolver);
        $features->method('action_handler')->willReturn($this->createMock(\local_mxaimanager\app\ai\feature\action_handler::class));
        $providers->method('repository')->willReturn($repository);
        $repository->method('get_by_id')->with(3)->willReturn($provider);
        $provider->method('get_classname')->willReturn($class);
        $resolver->expects($this->once())->method('get_provider_and_config')->with(chat_completion::class)
            ->willReturn([3, $config]);
        return (new handler($base, new entity()))->chat_identity();
    }

    public function test_returns_only_safe_resolved_identity(): void
    {
        $identity = $this->identity(\local_mxaimanager\app\ai\provider\providers\openai::class,
            ['chat_model' => 'gpt-example', 'api_key' => 'secret', 'base_url' => 'https://secret.example']);
        self::assertSame(['provider' => 'openai', 'model' => 'gpt-example'], $identity);
    }

    public function test_unknown_provider_and_invalid_model_are_not_inferred(): void
    {
        self::assertNull($this->identity('unknown_provider', ['chat_model' => 'gpt-example']));
        self::assertNull($this->identity(\local_mxaimanager\app\ai\provider\providers\openai::class,
            ['chat_model' => 'https://example.test/?key=secret']));
        self::assertNull($this->identity(\local_mxaimanager\app\ai\provider\providers\openai::class, []));
    }
}
