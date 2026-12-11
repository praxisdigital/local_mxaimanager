<?php

namespace local_mxaimanager\output\manage_features;


// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();

// @codeCoverageIgnoreEnd

global $CFG;
require_once($CFG->libdir . '/formslib.php');

use local_mxaimanager\app\ai\provider\entity;
use local_mxaimanager\app\ai\provider\providers\provider;
use local_mxaimanager\app\factory as base_factory;

class form extends \moodleform
{
    private base_factory $base_factory;
    private \local_mxaimanager\app\ai\feature\entity $feature;
    /** @var array<string, array<int, string>> Selectable options, excluding unavailable assignments. */
    private array $provider_options = [];

    public function __construct(
        base_factory $base_factory,
        \moodle_url $url,
        \local_mxaimanager\app\ai\feature\entity $feature
    ) {
        $this->base_factory = $base_factory;
        $this->feature = $feature;

        parent::__construct($url);

        $this->load_data();
    }

    private function load_data(): void
    {
        $mform = $this->_form;

        $features_actions = $this->base_factory->ai()->feature()->action()->repository()->get_all_by_feature_id(
            $this->feature->get_id()
        );

        foreach ($features_actions as $action) {
            $interface = $action->get_action_interface();
            $providerid = $action->get_provider_id();
            $mform->setDefault('provider_id_' . $interface, $providerid ?? 0);

            if (!$providerid || !isset($this->provider_options[$interface][$providerid])) {
                continue; // No provider settings can be loaded for an unavailable assignment.
            }

            $provider = $this->base_factory->ai()->provider()->repository()->get_by_id($providerid);

            /** @var provider $provider_class */
            $provider_class = $provider->get_classname();

            $prefix = $provider_class::get_provider_moodleform_element_prefix();

            $settings = json_decode($action->get_settings_json() ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            foreach ($settings as $key => $value) {
                $mform->setDefault($prefix . $key, $value);
            }
        }
    }

    protected function definition(): void
    {
        $mform = $this->_form;

        $features_actions = $this->base_factory->ai()->feature()->action()->repository()->get_all_by_feature_id(
            $this->feature->get_id()
        );

        $action_names = $this->base_factory->ai()->provider()->get_actions();
        foreach ($features_actions as $action) {
            $mform->addElement(
                'header',
                'header_' . $action->get_action_interface(),
                $action_names[$action->get_action_interface()]
            );
            $this->add_provider_settings($mform, $action);
        }

        $this->add_action_buttons();
    }

    public function validation($data, $files): array
    {
        $errors = parent::validation($data, $files);
        foreach ($this->provider_options as $action_interface => $options) {
            $field = 'provider_id_' . $action_interface;
            $submitted = $this->_form->getSubmitValue($field);
            $selected = $data[$field] ?? null;
            if (!is_scalar($submitted) || $selected === null || (string) $submitted !== (string) $selected ||
                    !isset($options[$selected])) {
                $errors[$field] = get_string('select_replacement_provider', 'local_mxaimanager');
            }
        }
        if ($errors !== []) {
            return $errors;
        }

        $interface = \local_mxaimanager\app\ai\provider\providers\interfaces\live_conversation::class;
        $providerid = (int) ($data['provider_id_' . $interface] ?? 0);
        if ($providerid) {
            $provider = $this->base_factory->ai()->provider()->repository()->get_by_id($providerid);
            if ($provider->get_classname() === \local_mxaimanager\app\ai\provider\providers\azure_voice_live::class) {
                $class = \local_mxaimanager\app\ai\provider\providers\azure_voice_live::class;
                $config = json_decode($provider->get_config_json(), true);
                $errors = $class::validate_action_voice_fields($data, is_array($config) ? $config : []);
            }
        }
        return $errors;
    }

    private function add_provider_settings(
        \MoodleQuickForm $mform,
        \local_mxaimanager\app\ai\feature\action\entity $action
    ): void {
        $providers = $this->base_factory->ai()->provider()->repository()->get_all()
            ->filter(static function (entity $provider) use ($action) {
                return is_a($provider->get_classname(), $action->get_action_interface(), true);
            });

        $this->add_provider_id($mform, $action, $providers);
        $this->add_provider_action_settings($mform, $action, $providers);
    }

    /**
     * @param \MoodleQuickForm $mform
     * @param \local_mxaimanager\app\ai\feature\action\entity $action
     * @param \local_mxaimanager\app\collection<entity> $providers
     * @return void
     * @throws \coding_exception
     */
    private function add_provider_id(
        \MoodleQuickForm $mform,
        \local_mxaimanager\app\ai\feature\action\entity $action,
        \local_mxaimanager\app\collection $providers
    ): void {
        $provider_options = $providers->to_list(static function (entity $provider) {
            return $provider->get_id();
        }, static function (entity $provider) {
            return $provider->get_name();
        })->to_array();

        $interface = $action->get_action_interface();
        $providerid = $action->get_provider_id();
        $unavailable = $providerid !== null && $providerid !== 0 && !isset($provider_options[$providerid]);
        $default_label = $provider_options === [] && !$unavailable
            ? get_string('no_available_providers', 'local_mxaimanager')
            : get_string('default');
        $options = [0 => $default_label] + $provider_options;
        $this->provider_options[$interface] = $options;
        if ($unavailable) {
            $options[$providerid] = get_string('assigned_provider_unavailable', 'local_mxaimanager');
        }

        $mform->addElement(
            'select',
            'provider_id_' . $interface,
            get_string('manage_features:form:provider_id', 'local_mxaimanager'),
            $options
        );
        $mform->setType('provider_id_' . $action->get_action_interface(), PARAM_INT);
    }

    /**
     * @param \MoodleQuickForm $mform
     * @param \local_mxaimanager\app\ai\feature\action\entity $action
     * @param \local_mxaimanager\app\collection<entity> $providers
     * @return void
     */
    private function add_provider_action_settings(
        \MoodleQuickForm $mform,
        \local_mxaimanager\app\ai\feature\action\entity $action,
        \local_mxaimanager\app\collection $providers
    ): void {
        $unique_provider_classes = $providers->to_list(static function (entity $provider) {
            return $provider->get_classname();
        }, static function (entity $provider) {
            return $provider->get_classname();
        });

        /** @var \local_mxaimanager\app\ai\provider\providers\provider|class-string $unique_provider_class */
        foreach ($unique_provider_classes as $unique_provider_class) {
            $prefix = $unique_provider_class::get_provider_moodleform_element_prefix();

            $unique_provider_class::action_moodleform_definition(
                $mform,
                $action->get_action_interface(),
                $prefix
            );

            // Hide provider settings if the provider is not selected.
            foreach ($mform->_elements as /** @var \HTML_QuickForm_element $element */ $element) {
                if (!is_string($element->getName())) {
                    continue; // Apparently some elements have no name...
                }

                if (!str_starts_with($element->getName(), $prefix)) {
                    continue;
                }

                if ($element->getAttribute('action') !== $action->get_action_interface()) {
                    continue;
                }

                $provider_ids_of_all_providers_except_this_type = $providers->filter(
                    static function (entity $p) use ($unique_provider_class) {
                        return $p->get_classname() !== $unique_provider_class;
                    }
                )->map(static function (entity $provider) {
                    return (string)$provider->get_id();
                })->to_array(true);
                $provider_ids_of_all_providers_except_this_type[] = '0'; // Also hide if 'default' is selected.
                $providerid = $action->get_provider_id();
                if ($providerid !== null && !isset($this->provider_options[$action->get_action_interface()][$providerid])) {
                    $provider_ids_of_all_providers_except_this_type[] = (string) $providerid;
                }

                $mform->hideIf(
                    $element->getName(),
                    'provider_id_' . $action->get_action_interface(),
                    'in',
                    implode('|', $provider_ids_of_all_providers_except_this_type)
                );
            }
        }
    }
}
