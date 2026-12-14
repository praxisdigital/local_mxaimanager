<?php

namespace local_mxaimanager\app\ai\feature;

use local_mxaimanager\app\factory as base_factory;

defined('MOODLE_INTERNAL') || die();

/**
 * Persists AI usage metrics without request or response content.
 */
class usage_logger
{
    public function __construct(private base_factory $base_factory)
    {
    }

    /**
     * Store a usage row. Never persist the caller's PHP session identifier.
     *
     * @param array $record Raw usage row.
     */
    public function insert(array $record): void
    {
        $record['request_json'] = '{}';
        $record['response_json'] = '{}';
        // A fresh correlation identifier cannot be used to recover or reuse a Moodle session.
        $record['session_id'] = bin2hex(random_bytes(16));
        $this->base_factory->db()->insert_record('local_mxaimanager_feature_action_usage_logs', $record);
    }
}
