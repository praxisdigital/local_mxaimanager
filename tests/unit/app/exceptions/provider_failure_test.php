<?php

namespace local_mxaimanager\unit\app\exceptions;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\exceptions\invalid_provider_instance_response;
use local_mxaimanager\app\exceptions\provider_failure;

class provider_failure_test extends \base_testcase
{
    public static function failures(): array
    {
        return [
            'rate limit' => [429, 0, 'not json secret', ['retry-after' => '5'], 'rate_limit', true, 5],
            'long rate limit' => [429, 0, '', ['Retry-After' => '3600'], 'rate_limit', false, 3600],
            'quota' => [429, 0, '{"error":{"code":"insufficient_quota","message":"secret"}}', [], 'quota', false, null],
            'server' => [503, 0, '<html>secret</html>', [], 'server_error', true, null],
            'server delay' => [503, 0, '', ['Retry-After' => '15'], 'server_error', true, 15],
            'not implemented' => [501, 0, '', [], 'server_error', false, null],
            'timeout' => [0, 28, false, [], 'timeout', true, null],
            'authentication' => [401, 0, '', [], 'auth', false, null],
            'forbidden' => [403, 0, '', [], 'auth', false, null],
            'context' => [400, 0, '{"error":{"code":"context_length_exceeded"}}', [], 'context_exceeded', false, null],
            'other error' => [404, 0, '', [], 'provider_error', false, null],
            'text is not a quota code' => [429, 0, '{"error":{"message":"insufficient_quota secret"}}', [],
                'rate_limit', true, null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function test_failure(
        int $status,
        int $errno,
        mixed $response,
        array $headers,
        string $category,
        bool $retryable,
        ?int $retryafter
    ): void {
        $curl = $this->createMock(\curl::class);
        $curl->method('get_info')->willReturn(['http_code' => $status]);
        $curl->method('get_errno')->willReturn($errno);
        $curl->method('getResponse')->willReturn($headers);
        try {
            provider_failure::check($curl, $response);
            $this->fail('Expected provider failure');
        } catch (provider_failure $e) {
            $this->assertInstanceOf(invalid_provider_instance_response::class, $e);
            $this->assertSame($category, $e->category);
            $this->assertSame($retryable, $e->retryable);
            $this->assertSame($retryafter, $e->retry_after);
            $this->assertSame($status ?: null, $e->http_status);
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function test_success_and_unsupported_tool_statuses_are_deferred(): void
    {
        foreach ([200, 400, 422] as $status) {
            $curl = $this->createMock(\curl::class);
            $curl->method('get_info')->willReturn(['http_code' => $status]);
            $curl->method('get_errno')->willReturn(0);
            provider_failure::check($curl, '{"error":{"message":"tools not supported"}}');
        }
        $this->assertTrue(true);
    }
}
