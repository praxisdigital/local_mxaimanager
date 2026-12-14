<?php

namespace local_mxaimanager\app\ai\provider\providers\interfaces;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\completion_options;

/** Optional per-completion configuration for chat providers. */
interface configurable_chat
{
    public function with_options(completion_options $options): static;
}
