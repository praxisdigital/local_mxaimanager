<?php

namespace local_mxaimanager;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/upgradelib.php');
require_once($CFG->dirroot . '/local/mxaimanager/db/upgrade.php');

class upgrade_test extends \advanced_testcase
{
    public function test_upgrade_clears_legacy_session_ids_without_deleting_logs(): void
    {
        global $DB;

        $this->resetAfterTest(true);
        $table = 'local_mxaimanager_feature_action_usage_logs';
        foreach (['first-session-secret', 'second-session-secret'] as $index => $sessionid) {
            $DB->insert_record($table, [
                'feature_id' => $index + 1,
                'request_json' => '{"prompt":"keep"}',
                'response_json' => '{"response":"keep"}',
                'input_tokens' => 12,
                'output_tokens' => 34,
                'session_id' => $sessionid,
                'user_id' => $index + 2,
                'timecreated' => 1234567890,
            ]);
        }
        $before = $DB->get_records($table, null, 'id');
        set_config('version', 2026111101, 'local_mxaimanager');
        set_config('log_level', 'debug', 'local_mxaimanager');
        set_config('debug_expires', time() + 3600, 'local_mxaimanager');

        self::assertTrue(xmldb_local_mxaimanager_upgrade(2026111101));

        $after = $DB->get_records($table, null, 'id');
        self::assertCount(2, $after);
        foreach ($before as $id => $record) {
            self::assertSame('legacy-cleared', $after[$id]->session_id);
            $record->session_id = 'legacy-cleared';
            self::assertEquals($record, $after[$id]);
        }
        self::assertEquals(2026121400, get_config('local_mxaimanager', 'version'));
        self::assertFalse(get_config('local_mxaimanager', 'log_level'));
        self::assertFalse(get_config('local_mxaimanager', 'debug_expires'));

        // A subsequent upgrade must not clear newly written correlation values.
        $DB->set_field($table, 'session_id', 'new-opaque-correlation', ['id' => array_key_first($after)]);
        self::assertTrue(xmldb_local_mxaimanager_upgrade(2026121400));
        self::assertSame('new-opaque-correlation', $DB->get_field($table, 'session_id', ['id' => array_key_first($after)]));
    }
}
