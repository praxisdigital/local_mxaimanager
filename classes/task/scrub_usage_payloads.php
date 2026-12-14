<?php

namespace local_mxaimanager\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Remove expired request and response payloads from usage logs.
 */
class scrub_usage_payloads extends \core\task\scheduled_task
{
    public function get_name(): string
    {
        return get_string('task:scrub_usage_payloads', 'local_mxaimanager');
    }

    public function execute(): void
    {
        (new \local_mxaimanager\app\ai\usage_log\repository())->scrub_payloads(time() - 7 * DAYSECS);
    }
}
