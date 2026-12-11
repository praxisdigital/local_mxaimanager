<?php

namespace local_mxaimanager\output\manage_providers;


// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();

// @codeCoverageIgnoreEnd

use core\output\named_templatable;
use renderable;
use renderer_base;
use local_mxaimanager\app\factory as base_factory;

class browse implements named_templatable, renderable
{
    private base_factory $base_factory;
    private \moodle_url $url;
    private default_provider_form $default_provider_form;

    public function __construct(
        base_factory $base_factory,
        \moodle_url $url,
        default_provider_form $default_provider_form
    ) {
        $this->base_factory = $base_factory;
        $this->url = $url;
        $this->default_provider_form = $default_provider_form;
    }

    public function get_template_name(renderer_base $renderer): string
    {
        return 'local_mxaimanager/manage_providers/browse';
    }

    public function export_for_template(renderer_base $output): array
    {
        $table = new table($this->base_factory, $this->url);
        $missing_default_actions = $this->base_factory->ai()->default_provider()->resolver()->get_actions_without_default();

        return [
            'providers' => true,
            'table_html' => $table->get_html(25),
            'default_provider_form_html' => $this->default_provider_form->render(),
            'has_missing_default_providers' => $missing_default_actions !== [],
            'missing_default_actions' => $missing_default_actions,
        ];
    }
}
