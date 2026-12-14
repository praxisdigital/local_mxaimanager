<?php

namespace local_mxaimanager\app\ai\usage_log;

class repository_test extends \advanced_testcase
{
    public function test_scrubs_only_expired_payloads_and_preserves_metrics(): void
    {
        global $DB;

        $this->resetAfterTest(true);
        $table = 'local_mxaimanager_feature_action_usage_logs';
        $cutoff = time() - 7 * DAYSECS;
        $base = [
            'feature_id' => 42,
            'request_json' => '{"prompt":"private"}',
            'response_json' => '{"answer":"private"}',
            'input_tokens' => 123,
            'output_tokens' => 456,
            'session_id' => 'legacy-or-correlated-session',
            'user_id' => 2,
            'timecreated' => $cutoff - 1,
        ];
        $old = $DB->insert_record($table, $base);
        $boundary = $DB->insert_record($table, array_replace($base, ['timecreated' => $cutoff]));
        $partial = $DB->insert_record($table, array_replace($base, ['request_json' => '{}']));
        $already = $DB->insert_record($table, array_replace($base, ['request_json' => '{}', 'response_json' => '{}']));
        $recent = $DB->insert_record($table, array_replace($base, ['timecreated' => $cutoff + 1]));

        $repository = new repository();
        $repository->scrub_payloads($cutoff, 2);
        $repository->scrub_payloads($cutoff, 2);

        foreach ([$old, $boundary, $partial, $already] as $id) {
            $record = $DB->get_record($table, ['id' => $id], '*', MUST_EXIST);
            self::assertSame('{}', $record->request_json);
            self::assertSame('{}', $record->response_json);
            self::assertEquals(42, $record->feature_id);
            self::assertEquals(123, $record->input_tokens);
            self::assertEquals(456, $record->output_tokens);
            self::assertSame('legacy-or-correlated-session', $record->session_id);
            self::assertEquals(2, $record->user_id);
            self::assertEquals($id === $boundary ? $cutoff : $cutoff - 1, $record->timecreated);
        }
        $record = $DB->get_record($table, ['id' => $recent], '*', MUST_EXIST);
        self::assertSame($base['request_json'], $record->request_json);
        self::assertSame($base['response_json'], $record->response_json);
        self::assertEquals($cutoff + 1, $record->timecreated);
    }

    public function test_scheduled_task_scrubs_expired_payloads(): void
    {
        global $DB;

        $this->resetAfterTest(true);
        $table = 'local_mxaimanager_feature_action_usage_logs';
        $id = $DB->insert_record($table, [
            'feature_id' => 1,
            'request_json' => '{"prompt":"private"}',
            'response_json' => '{"answer":"private"}',
            'input_tokens' => 1,
            'output_tokens' => 2,
            'session_id' => 'session',
            'user_id' => 2,
            'timecreated' => time() - 8 * DAYSECS,
        ]);
        (new \local_mxaimanager\task\scrub_usage_payloads())->execute();
        $record = $DB->get_record($table, ['id' => $id], '*', MUST_EXIST);
        self::assertSame('{}', $record->request_json);
        self::assertSame('{}', $record->response_json);
    }
}
