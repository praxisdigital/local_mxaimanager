<?php

namespace local_mxaimanager\output\manage_providers;


// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();

// @codeCoverageIgnoreEnd

use core\output\named_templatable;
use renderable;
use renderer_base;
use local_mxaimanager\app\factory as base_factory;

class delete implements named_templatable, renderable
{
    private base_factory $base_factory;
    private int $provider_id;

    public function __construct(base_factory $base_factory, int $provider_id)
    {
        $this->base_factory = $base_factory;
        $this->provider_id = $provider_id;
    }

    public function get_template_name(renderer_base $renderer): string
    {
        return 'local_mxaimanager/manage_providers/delete';
    }

    public function export_for_template(renderer_base $output): array
    {
        $ai = $this->base_factory->ai();
        $provider = $ai->provider()->repository()->get_by_id($this->provider_id);
        $action_labels = $ai->provider()->get_actions();
        $default_actions = [];
        foreach ($ai->default_provider()->repository()->get_all_by_provider_id($this->provider_id) as $default) {
            $interface = $default->get_action_interface();
            $default_actions[] = $action_labels[$interface] ?? $interface;
        }

        $feature_actions = [];
        foreach ($ai->feature()->action()->repository()->get_existing_feature_assignments($this->provider_id) as $assignment) {
            $feature_actions[] = [
                'name' => get_string($assignment->name_identifier, $assignment->component),
                'url' => (new \moodle_url('/local/mxaimanager/view.php', [
                    'view' => 'manage_features',
                    'action' => 'edit',
                    'id' => $assignment->feature_id,
                ]))->out(false),
                'action' => $action_labels[$assignment->action_interface] ?? $assignment->action_interface,
            ];
        }

        return [
            'providers' => true,
            'id' => $this->provider_id,
            'name' => $provider->get_name(),
            'in_use' => $default_actions !== [] || $feature_actions !== [],
            'default_actions' => $default_actions,
            'feature_actions' => $feature_actions,
            'sesskey' => sesskey(),
            'delete_url' => (new \moodle_url('/local/mxaimanager/view.php', [
                'view' => 'manage_providers',
                'action' => 'delete',
            ]))->out(false),
            'cancel_url' => (new \moodle_url('/local/mxaimanager/view.php', [
                'view' => 'manage_providers',
                'action' => 'browse',
            ]))->out(false),
        ];
    }
}
