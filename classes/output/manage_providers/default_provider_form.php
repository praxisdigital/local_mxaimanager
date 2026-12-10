<?php

namespace local_mxaimanager\output\manage_providers;


// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();

// @codeCoverageIgnoreEnd

global $CFG;
require_once($CFG->libdir . '/formslib.php');

use local_mxaimanager\app\ai\provider\entity;
use local_mxaimanager\app\factory as base_factory;

class default_provider_form extends \moodleform
{
    private base_factory $base_factory;

    public function __construct(
        base_factory $base_factory,
        \moodle_url $url,
    ) {
        $this->base_factory = $base_factory;

        parent::__construct($url);
    }

    /**
     * @param \local_mxaimanager\app\collection<\local_mxaimanager\app\ai\default_provider\entity> $default_providers
     * @return void
     */
    public function load_data(\local_mxaimanager\app\collection $default_providers): void
    {
        $data = [];
        foreach ($default_providers as $default_provider) {
            $data[$default_provider->get_action_interface()] = (string)$default_provider->get_provider_id();
        }

        $this->set_data($data);
    }

    protected function definition(): void
    {
        $mform = $this->_form;

        $this->add_default_actions($mform);

        $this->add_action_buttons();
    }

    private function add_default_actions(\MoodleQuickForm $mform): void
    {
        $actions = $this->base_factory->ai()->provider()->get_actions();
        $repository = $this->base_factory->ai()->provider()->repository();
        foreach ($actions as $interface => $action) {
            $providers_supporting_action = $this->base_factory->ai()->provider()->get_providers_supporting_action(
                $interface
            );
            $configured_providers_supporting_action = $repository->get_all_by_classnames($providers_supporting_action);

            $options = $configured_providers_supporting_action->to_list(static function (entity $provider) {
                return $provider->get_id();
            }, static function (entity $provider) {
                return $provider->get_name();
            })->to_array();

            if (empty($options)) {
                $options[0] = get_string('no_available_providers', 'local_mxaimanager');
            } else {
                $fallback = $repository->get_preconfigured_default($interface);
                $unset_label = $fallback === null ? get_string('none') :
                    get_string('use_preconfigured_default', 'local_mxaimanager', $fallback->get_name());
                $options = [0 => $unset_label] + $options;
            }

            $mform->addElement('select', $interface, $action, $options);
        }
    }
}
