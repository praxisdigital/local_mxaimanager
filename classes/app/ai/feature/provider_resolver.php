<?php

namespace local_mxaimanager\app\ai\feature;


// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();

// @codeCoverageIgnoreEnd

use Exception;
use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;
use local_mxaimanager\app\exceptions\no_provider_instance_configured;
use local_mxaimanager\app\factory as base_factory;

class provider_resolver
{
    private base_factory $base_factory;
    private entity $feature;

    public function __construct(base_factory $base_factory, entity $feature)
    {
        $this->base_factory = $base_factory;
        $this->feature = $feature;
    }

    /**
     * @param string $action_interface
     * @return array{0: ?int, 1: ?array}|array{}
     */
    private function get_feature_action_provider_id_and_settings_json(string $action_interface): array
    {
        try {
            // Get the feature action.
            $feature_action = $this->base_factory->ai()->feature()->action()->repository(
            )->get_by_feature_id_and_action_interface($this->feature->get_id(), $action_interface);

            // Attempt to get the provider & settings from the feature action.
            if ($feature_action->get_provider_id() !== null) {
                if ($action_interface === \local_mxaimanager\app\ai\provider\providers\interfaces\live_conversation::class &&
                        $feature_action->get_provider_id() === 0) {
                    throw new invalid_provider_instance_configuration('Invalid live conversation provider ID');
                }
                $rawsettings = $feature_action->get_settings_json();
                $islive = $action_interface === \local_mxaimanager\app\ai\provider\providers\interfaces\live_conversation::class;
                $json = ($islive ? $rawsettings === null || $rawsettings === '' : empty($rawsettings)) ? null : json_decode(
                    $rawsettings,
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );
                if ($islive && $rawsettings !== null && $rawsettings !== '' && !is_array($json)) {
                    throw new invalid_provider_instance_configuration('Invalid live conversation action settings');
                }

                return [
                    $feature_action->get_provider_id(),
                    $json
                ];
            }
        } catch (\JsonException $e) {
            if ($action_interface === \local_mxaimanager\app\ai\provider\providers\interfaces\live_conversation::class) {
                throw new invalid_provider_instance_configuration('Invalid live conversation action settings', previous: $e);
            }
        } catch (\dml_missing_record_exception $e) {
            // No feature action, fall back to the default.
        }

        return [null, null];
    }

    /**
     * @param string $action_interface
     * @return int
     * @throws no_provider_instance_configured
     */
    private function get_default_action_provider_id(string $action_interface): int
    {
        try {
            // Get the default action provider.
            $default_action_provider = $this->base_factory->ai()->default_provider()->repository(
            )->get_by_action_interface($action_interface);
            $provider_id = $default_action_provider->get_provider_id();
            if ($provider_id !== 0) {
                return $provider_id;
            }
            // Older saves could store zero instead of clearing the explicit default.
        } catch (\dml_missing_record_exception $e) {
            // No saved default; try the preconfigured fallback.
        }
        $fallback = $this->base_factory->ai()->provider()->repository()->get_preconfigured_default($action_interface);
        if ($fallback !== null) {
            return $fallback->get_id();
        }
        throw new no_provider_instance_configured(
            "No default provider configured for action interface {$action_interface}", previous: $e ?? null
        );
    }

    /**
     * @param string $action_interface
     * @return array{0: int, 1: array}
     * @throws no_provider_instance_configured
     * @throws invalid_provider_instance_configuration
     */
    public function get_provider_and_config(string $action_interface): array
    {
        // Try to get the provider & settings configured for the feature action.
        [$provider_id, $settings_json] = $this->get_feature_action_provider_id_and_settings_json($action_interface);

        // If not set, fall back to the configured default provider for the action.
        if (empty($provider_id)) {
            $provider_id = $this->get_default_action_provider_id($action_interface);
            $settings_json = [];
        }

        // Get the provider config JSON.
        try {
            $provider_config_json = json_decode(
                $this->base_factory->ai()->provider()->repository()->get_by_id($provider_id)->get_config_json(),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if ($action_interface === \local_mxaimanager\app\ai\provider\providers\interfaces\live_conversation::class) {
                if ($settings_json !== null && !is_array($settings_json)) {
                    throw new invalid_provider_instance_configuration('Invalid live conversation action settings');
                }
                // Empty action fields inherit the selected provider instance's settings.
                $settings_json = array_filter($settings_json ?? [], static fn($value) => $value !== '' && $value !== null);
                $settings_json = array_intersect_key($settings_json, array_flip(['model', 'voice', 'silence_ms']));
            }
            $config_json = array_merge($provider_config_json, $settings_json ?? []);

            return [$provider_id, $config_json];
        } catch (\Throwable $t) {
            throw new invalid_provider_instance_configuration(
                'Invalid provider instance configuration for provider ID: ' . $provider_id, previous: $t
            );
        }
    }
}
