<?php

namespace local_mxaimanager\unit\app\ai\provider;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\completion_capabilities;
use local_mxaimanager\app\ai\provider\completion_options;
use local_mxaimanager\app\ai\provider\providers\mistral;
use local_mxaimanager\app\ai\provider\providers\nebius;
use local_mxaimanager\app\ai\provider\providers\ollama;
use local_mxaimanager\app\ai\provider\providers\openai;
use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;

class completion_options_test extends \base_testcase
{
    public function test_defaults_and_boundaries(): void
    {
        $defaults = new completion_options();
        $this->assertSame(10, $defaults->max_continuations);
        $this->assertNull($defaults->max_output_tokens);
        $this->assertFalse($defaults->parallel_tool_calls);

        $options = new completion_options(0, 1, 1, str_repeat('a', 64), '24h', true);
        $this->assertSame(0, $options->max_continuations);
        $this->assertSame('24h', $options->cache_retention);
    }

    public static function invalid_options(): array
    {
        return [
            'negative continuations' => [['max_continuations' => -1]],
            'excessive continuations' => [['max_continuations' => 11]],
            'zero tokens' => [['max_output_tokens' => 0]],
            'negative tokens' => [['max_output_tokens' => -1]],
            'zero timeout' => [['timeout_seconds' => 0]],
            'negative timeout' => [['timeout_seconds' => -1]],
            'empty key' => [['cache_key' => '']],
            'long key' => [['cache_key' => str_repeat('a', 65)]],
            'unsafe key' => [['cache_key' => "key\nvalue"]],
            'invalid retention' => [['cache_retention' => 'forever']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_options')]
    public function test_invalid_options_are_rejected(array $arguments): void
    {
        $this->expectException(invalid_provider_instance_configuration::class);
        new completion_options(...$arguments);
    }

    public function test_provider_capabilities_match_transports(): void
    {
        foreach ([
            [openai::class, true, true, true],
            [mistral::class, true, true, false],
            [nebius::class, true, false, false],
            [ollama::class, true, false, false],
            [\stdClass::class, false, false, false],
        ] as [$class, $supported, $parallel, $cache]) {
            $provider = $class === \stdClass::class ? new \stdClass() : $this->createMock($class);
            $capabilities = completion_capabilities::for_provider($provider);
            $this->assertSame($supported, $capabilities->tools);
            $this->assertSame($parallel, $capabilities->parallel_tool_calls);
            $this->assertSame($cache, $capabilities->cache_key);
            $this->assertSame($cache, $capabilities->cache_retention);
            $this->assertSame($supported, $capabilities->timeout_seconds);
            $this->assertSame($supported, $capabilities->max_output_tokens);
        }
    }

    public function test_supported_options_are_accepted(): void
    {
        $capabilities = completion_capabilities::for_provider($this->createMock(openai::class));
        $capabilities->validate(new completion_options(10, 100, 30, 'safe-key', 'in-memory', true), true);
        $this->assertTrue(true);
    }

    public static function unsupported_options(): array
    {
        return [
            'unknown tools' => [\stdClass::class, [], true],
            'unknown timeout' => [\stdClass::class, ['timeout_seconds' => 1], false],
            'unknown output tokens' => [\stdClass::class, ['max_output_tokens' => 1], false],
            'mistral cache key' => [mistral::class, ['cache_key' => 'key'], false],
            'mistral retention' => [mistral::class, ['cache_retention' => '24h'], false],
            'nebius parallel' => [nebius::class, ['parallel_tool_calls' => true], true],
            'ollama parallel' => [ollama::class, ['parallel_tool_calls' => true], true],
            'parallel without tools' => [openai::class, ['parallel_tool_calls' => true], false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsupported_options')]
    public function test_unsupported_options_are_rejected(string $class, array $arguments, bool $tools): void
    {
        $provider = $class === \stdClass::class ? new \stdClass() : $this->createMock($class);
        $this->expectException(invalid_provider_instance_configuration::class);
        completion_capabilities::for_provider($provider)->validate(new completion_options(...$arguments), $tools);
    }
}
