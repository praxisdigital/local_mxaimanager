<?php

namespace local_mxaimanager\app\ai\default_provider;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\exceptions\no_provider_instance_configured;
use local_mxaimanager\app\factory as base_factory;

class resolver
{
    public function __construct(private base_factory $base_factory)
    {
    }

    /**
     * Prefer an explicit default; treat legacy zero IDs like an unset default.
     *
     * @throws no_provider_instance_configured
     */
    public function get_provider_id(string $action_interface): int
    {
        $ai = $this->base_factory->ai();
        try {
            $provider_id = $ai->default_provider()->repository()
                ->get_by_action_interface($action_interface)->get_provider_id();
            if ($provider_id !== 0) {
                return $provider_id;
            }
        } catch (\dml_missing_record_exception $e) {
            // No saved default; try the preconfigured fallback.
        }

        $fallback = $ai->provider()->repository()->get_preconfigured_default($action_interface);
        if ($fallback !== null) {
            return $fallback->get_id();
        }
        throw new no_provider_instance_configured(
            "No default provider configured for action interface {$action_interface}", previous: $e ?? null
        );
    }

    /**
     * List the registered actions whose effective default is absent or does not support the action.
     *
     * @return string[] Action labels, in display order.
     */
    public function get_actions_without_default(): array
    {
        $providers = $this->base_factory->ai()->provider();
        $repository = $providers->repository();
        $missing = [];
        foreach ($providers->get_actions() as $interface => $label) {
            try {
                $provider = $repository->get_by_id($this->get_provider_id($interface));
                if (is_a($provider->get_classname(), $interface, true)) {
                    continue;
                }
            } catch (no_provider_instance_configured | \dml_missing_record_exception) {
                // No default, or its provider no longer exists.
            }
            $missing[] = $label;
        }
        return $missing;
    }
}
