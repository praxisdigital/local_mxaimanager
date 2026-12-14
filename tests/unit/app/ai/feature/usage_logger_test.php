<?php

namespace local_mxaimanager\unit\app\ai\feature;

use advanced_testcase;
use local_mxaimanager\app\ai\feature\usage_logger;
use local_mxaimanager\app\factory;

defined('MOODLE_INTERNAL') || die();

class usage_logger_test extends advanced_testcase
{
    public function test_only_metrics_are_stored_even_with_obsolete_settings(): void
    {
        $this->resetAfterTest();
        $db = $this->createMock(\moodle_database::class);
        $factory = $this->createMock(factory::class);
        $factory->method('db')->willReturn($db);
        $captured = [];
        $db->expects($this->exactly(3))->method('insert_record')->willReturnCallback(
            static function ($table, $record) use (&$captured) {
                $captured[] = $record;
                return 1;
            }
        );
        $logger = new usage_logger($factory);
        $input = ['request_json' => '{"prompt":"private","usage":{"total_tokens":12}}',
            'response_json' => '{"answer":"private"}', 'session_id' => 'raw-session', 'input_tokens' => 42];
        set_config('debug_expires', time() + 1800, 'local_mxaimanager');
        foreach (['metrics', 'diagnostics', 'debug'] as $level) {
            set_config('log_level', $level, 'local_mxaimanager');
            $logger->insert($input);
        }
        foreach ($captured as $row) {
            $this->assertSame('{}', $row['request_json']);
            $this->assertSame('{}', $row['response_json']);
            $this->assertSame(42, $row['input_tokens']);
            $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $row['session_id']);
            $this->assertNotSame('raw-session', $row['session_id']);
        }
        $this->assertCount(3, array_unique(array_column($captured, 'session_id')));
    }
}
