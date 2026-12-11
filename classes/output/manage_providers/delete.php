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
        $features = [];
        $feature_repository = $ai->feature()->repository();
        foreach ($ai->feature()->action()->repository()->get_all_by_provider_id($this->provider_id) as $action) {
            $featureid = $action->get_feature_id();
            if (!isset($features[$featureid])) {
                $feature = $feature_repository->get_by_id($featureid);
                $features[$featureid] = [
                    'name' => get_string($feature->get_name_identifier(), $feature->get_component()),
                    'url' => (new \moodle_url('/local/mxaimanager/view.php', [
                        'view' => 'manage_features',
                        'action' => 'edit',
                        'id' => $featureid,
                    ]))->out(false),
                ];
            }
            $interface = $action->get_action_interface();
            $feature_actions[] = $features[$featureid] + ['action' => $action_labels[$interface] ?? $interface];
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
