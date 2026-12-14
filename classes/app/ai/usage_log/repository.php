<?php

namespace local_mxaimanager\app\ai\usage_log;

defined('MOODLE_INTERNAL') || die();

/**
 * Retention operations on AI usage logs.
 */
class repository
{
    private const TABLE = 'local_mxaimanager_feature_action_usage_logs';
    private const BATCH_SIZE = 500;

    /**
     * Scrub payloads at or before the cutoff, retaining all other log fields.
     *
     * @param int $cutoff Latest creation time eligible for scrubbing.
     * @param int $batchsize Maximum number of records in each update.
     */
    public function scrub_payloads(int $cutoff, int $batchsize = self::BATCH_SIZE): void
    {
        global $DB;

        if ($batchsize < 1) {
            throw new \coding_exception('Batch size must be positive');
        }

        // Comparing only three characters distinguishes "{}" from longer JSON.
        // sql_compare_text also supports databases whose TEXT columns are CLOBs.
        $request = $DB->sql_compare_text('request_json', 3);
        $response = $DB->sql_compare_text('response_json', 3);
        $lastid = 0;
        do {
            $records = $DB->get_records_select(
                self::TABLE,
                "timecreated <= :cutoff AND id > :lastid AND ($request <> :emptyrequest OR $response <> :emptyresponse)",
                ['cutoff' => $cutoff, 'lastid' => $lastid, 'emptyrequest' => '{}', 'emptyresponse' => '{}'],
                'id ASC',
                'id',
                0,
                $batchsize
            );
            if (!$records) {
                break;
            }
            $ids = array_keys($records);
            $lastid = (int)end($ids);
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'logid');
            $params['request'] = '{}';
            $params['response'] = '{}';
            $params['cutoff'] = $cutoff;
            $DB->execute(
                'UPDATE {' . self::TABLE . "} SET request_json = :request, response_json = :response
                  WHERE id $insql AND timecreated <= :cutoff",
                $params
            );
        } while (count($records) === $batchsize);
    }
}
