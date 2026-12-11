<?php

class behat_local_mxaimanager extends behat_base
{
    /**
     * Create an Azure provider and a feature with an unassigned live conversation action.
     *
     * @Given /^an Azure Voice Live provider and live conversation feature exist$/
     */
    public function create_azure_live_feature(): void
    {
        $ai = \local_mxaimanager\app\factory::make()->ai();
        $now = time();
        $ai->provider()->repository()->insert($ai->provider()->entity()
            ->set_name('Azure live feature provider')
            ->set_classname(\local_mxaimanager\app\ai\provider\providers\azure_voice_live::class)
            ->set_config_json(json_encode([
                'endpoint' => 'https://example.services.ai.azure.com',
                'api_key' => 'synthetic-azure-test-key',
                'transcription_model' => 'azure-speech',
            ], JSON_THROW_ON_ERROR))
            ->set_timecreated($now)
            ->set_timemodified($now));
        $featureid = $ai->feature()->repository()->insert($ai->feature()->entity()
            ->set_component('local_mxaimanager')
            ->set_name_identifier('live_conversation')
            ->set_description_identifier('pluginname'));
        $actions = $ai->feature()->action();
        $actions->repository()->insert($actions->entity()
            ->set_feature_id($featureid)
            ->set_action_interface(\local_mxaimanager\app\ai\provider\providers\interfaces\live_conversation::class));
    }

    /**
     * Check that mxaimanager is set up with an ai provider instance
     *
     * @Given /^I check that mxaimanager "(?P<has_or_has_not>has|has not)" an AI provider instance configured$/
     */
    public function i_check_that_mxaimanager_has_or_has_not_an_AI_provider_instance_configured(string $has_or_has_not): void
    {
        $url = new \moodle_url('/local/mxaimanager/view.php', ['view' => 'manage', 'action' => 'index']);
        $this->execute('behat_general::i_visit', [$url->out_as_local_url(false)]);

        $css_selector = '.alert-success';

        if ($has_or_has_not === 'has not') {
            $css_selector = '.alert-danger';
        }

        $this->execute('behat_general::should_be_visible',
            [$css_selector, 'css_element']);

    }
}
