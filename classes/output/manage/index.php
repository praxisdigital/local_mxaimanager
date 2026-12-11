<?php

namespace local_mxaimanager\output\manage;


// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();

// @codeCoverageIgnoreEnd

use core\output\named_templatable;
use renderable;
use renderer_base;
use local_mxaimanager\app\factory as base_factory;

class index implements named_templatable, renderable
{
    private base_factory $base_factory;

    public function __construct(base_factory $base_factory)
    {
        $this->base_factory = $base_factory;
    }

    public function get_template_name(renderer_base $renderer): string
    {
        return 'local_mxaimanager/manage/index';
    }

    public function export_for_template(renderer_base $output): array
    {
        $ai = $this->base_factory->ai();
        $missing_default_actions = $ai->default_provider()->resolver()->get_actions_without_default();

        return [
            'general' => true,
            'no_providers' => $ai->provider()->repository()->get_all()->empty(),
            'has_missing_default_providers' => $missing_default_actions !== [],
            'missing_default_actions' => $missing_default_actions,
        ];
    }
}
