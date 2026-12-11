<?php

namespace local_mxaimanager\integration\app\ai\feature;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\providers\azure_voice_live;
use local_mxaimanager\app\ai\provider\providers\interfaces\live_conversation;
use local_mxaimanager\app\controller\manage_features;
use local_mxaimanager\app\factory;
use local_mxaimanager\output\manage_features\form;
use PHPUnit\Framework\Attributes\DataProvider;

/** Exercises actual resolver and provider repositories without a network request. */
class live_conversation_test extends \advanced_testcase
{
    private const SDP = "v=0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetAfterTest();
    }

    public function test_preconfigured_default_and_explicit_action_override(): void
    {
        global $CFG, $DB;
        $curl = $this->createMock(\curl::class);
        $factory = $this->getMockBuilder(factory::class)->onlyMethods(['curl'])->getMock();
        $factory->method('curl')->willReturn($curl);
        $curl->method('get_info')->willReturn(['http_code' => 201]);
        $curl->method('get_errno')->willReturn(0);
        $curl->expects($this->exactly(2))->method('setHeader')->with([
            'api-key: synthetic-integration-key', 'Accept: application/sdp',
        ]);
        $curl->expects($this->exactly(2))->method('post')->willReturnCallback(
            function ($url, $fields) {
                $session = json_decode($fields['session'], true, 512, JSON_THROW_ON_ERROR);
                $this->assertSame('da-DK-JeppeNeural', $session['voice']['name']);
                $this->assertSame(1000, $session['turn_detection']['silence_duration_ms']);
                return self::SDP;
            }
        );
        $CFG->local_mxaimanager_preconfigured_providers = [[
            'name' => 'Azure live', 'classname' => azure_voice_live::class,
            'endpoint' => 'https://resource.services.ai.azure.com', 'api_key' => 'synthetic-integration-key',
            'voice' => 'da-DK-JeppeNeural', 'silence_ms' => 1000, 'default_unless_explicitly_set' => true,
        ]];
        $feature = $factory->ai()->feature()->entity()->set_id(7654321);
        $handler = $factory->ai()->feature()->handler($feature);
        $provider = $handler->resolve_live_conversation();
        $this->assertInstanceOf(live_conversation::class, $provider);
        $this->assertSame(self::SDP, $provider->open_live_conversation(self::SDP, 'instruction', '', 1));

        $action = $factory->ai()->feature()->action()->entity()->set_feature_id($feature->get_id())
            ->set_action_interface(live_conversation::class)->set_provider_id(-1)
            ->set_settings_json('{"model":"","voice":"","silence_ms":""}');
        $factory->ai()->feature()->action()->repository()->insert($action);
        $provider = $handler->resolve_live_conversation();
        $this->assertSame(self::SDP, $provider->open_live_conversation(self::SDP, 'instruction', '', 1));
        $this->assertSame(0, $DB->count_records('local_mxaimanager_feature_action_usage_logs', ['feature_id' => $feature->get_id()]));
    }

    public function test_missing_provider_and_saved_default(): void
    {
        global $CFG;
        $this->preventResetByRollback();
        $CFG->local_mxaimanager_preconfigured_providers = [];
        $factory = factory::make();
        $feature = $factory->ai()->feature()->entity()->set_id(7654322);
        $handler = $factory->ai()->feature()->handler($feature);
        $this->assertNull($handler->resolve_live_conversation());
        $provider = $factory->ai()->provider()->entity()->set_name('Azure live')
            ->set_classname(azure_voice_live::class)
            ->set_config_json(json_encode(['endpoint' => 'https://resource.services.ai.azure.com',
                'api_key' => 'synthetic-saved-key'], JSON_THROW_ON_ERROR))
            ->set_timecreated(time())->set_timemodified(time());
        $id = $factory->ai()->provider()->repository()->insert($provider);
        $stored = $factory->ai()->provider()->repository()->get_by_id($id);
        $config = json_decode($stored->get_config_json(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('synthetic-saved-key', $config['api_key']);
        $this->assertArrayNotHasKey('api_key_encrypted', $config);
        $default = $factory->ai()->default_provider()->entity()->set_action_interface(live_conversation::class)
            ->set_provider_id($id);
        $factory->ai()->default_provider()->repository()->insert_or_update($default);
        $this->assertInstanceOf(live_conversation::class, $handler->resolve_live_conversation());
    }

    public static function pause_overrides(): array
    {
        return [
            'zero overrides the provider' => ['0', '0'],
            'blank clears the override' => ['', 500],
        ];
    }

    #[DataProvider('pause_overrides')]
    public function test_edit_feature_saves_pause_override(string $submitted, string|int $expected): void
    {
        global $CFG;
        $this->setAdminUser();
        $CFG->local_mxaimanager_preconfigured_providers = [[
            'name' => 'Azure live', 'classname' => azure_voice_live::class,
            'endpoint' => 'https://resource.services.ai.azure.com', 'api_key' => 'synthetic-integration-key',
            'silence_ms' => 500,
        ]];

        $factory = factory::make();
        $feature = $this->create_feature_with_override($factory, '{"silence_ms":"750"}');
        $features = $factory->ai()->feature();
        $actions = $features->action()->repository();

        form::mock_submit([
            'id' => $feature->get_id(),
            'provider_id_' . live_conversation::class => '-1',
            azure_voice_live::get_provider_moodleform_element_prefix() . 'silence_ms' => $submitted,
        ]);
        try {
            (new manage_features($factory))->action('edit');
            $this->fail('Saving the feature should redirect to the feature list.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('redirecterrordetected', $exception->errorcode);
        }

        $saved = $actions->get_by_feature_id_and_action_interface($feature->get_id(), live_conversation::class);
        $this->assertSame($submitted === '' ? null : '{"silence_ms":"0"}', $saved->get_settings_json());
        [, $config] = $features->provider_resolver($factory, $feature)->get_provider_and_config(live_conversation::class);
        $this->assertSame($expected, $config['silence_ms']);
    }

    public function test_feature_form_rejects_model_override_incompatible_with_provider_transcription(): void
    {
        global $CFG, $PAGE;

        $this->setAdminUser();
        $CFG->local_mxaimanager_preconfigured_providers = [[
            'name' => 'Azure live', 'classname' => azure_voice_live::class,
            'endpoint' => 'https://resource.services.ai.azure.com', 'api_key' => 'synthetic-integration-key',
            'transcription_model' => 'azure-speech',
        ]];
        $factory = factory::make();
        $feature = $this->create_feature_with_override($factory, null);
        $url = new \moodle_url('/local/mxaimanager/view.php', ['view' => 'manage_features', 'action' => 'edit', 'id' => $feature->get_id()]);
        $PAGE->set_url($url);
        $PAGE->set_context(\context_system::instance());
        $prefix = azure_voice_live::get_provider_moodleform_element_prefix();
        form::mock_submit([
            'provider_id_' . live_conversation::class => '-1',
            $prefix . 'model' => 'gpt-realtime',
        ]);
        $form = new form($factory, $url, $feature);

        $this->assertFalse($form->is_validated());
        $html = $form->render();
        $this->assertStringContainsString(get_string('azure_live_incompatible_transcription', 'local_mxaimanager'), $html);
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $options = $xpath->query("//select[@name='{$prefix}transcription_model']/option");
        $values = [];
        foreach ($options as $option) {
            $values[] = $option->getAttribute('value');
        }
        $this->assertSame(['', azure_voice_live::AUTOMATIC_TRANSCRIPTION_OVERRIDE, 'azure-speech', 'mai-transcribe-2'], $values);
        foreach (['model', 'voice'] as $name) {
            $this->assertStringContainsString(get_string("azure_live_{$name}_help", 'local_mxaimanager'), $xpath->evaluate(
                "string(//input[@name='{$prefix}{$name}']/ancestor::div[contains(@class, ' fitem')][1]" .
                "//a[@data-bs-toggle='popover']/@data-bs-content)"
            ));
        }
    }

    public static function transcription_overrides(): array
    {
        return [
            'inherit provider setting' => ['', 'phi4-mm-realtime', 'azure-speech', 'azure-speech'],
            'automatic ignores the explicit provider setting' => [
                azure_voice_live::AUTOMATIC_TRANSCRIPTION_OVERRIDE, 'gpt-realtime', 'azure-speech', '',
            ],
            'explicit MAI' => ['mai-transcribe-2', 'gpt-realtime', 'azure-speech', 'mai-transcribe-2'],
            'explicit Azure Speech' => ['azure-speech', 'phi4-mm-realtime', 'mai-transcribe-2', 'azure-speech'],
        ];
    }

    #[DataProvider('transcription_overrides')]
    public function test_edit_feature_saves_transcription_override(
        string $submitted,
        string $model,
        string $providertranscription,
        string $expected
    ): void {
        global $CFG;
        $this->setAdminUser();
        $CFG->local_mxaimanager_preconfigured_providers = [[
            'name' => 'Azure live', 'classname' => azure_voice_live::class,
            'endpoint' => 'https://resource.services.ai.azure.com', 'api_key' => 'synthetic-integration-key',
            'transcription_model' => $providertranscription,
        ]];
        $factory = factory::make();
        $feature = $this->create_feature_with_override($factory, '{"transcription_model":"mai-transcribe-2"}');
        $features = $factory->ai()->feature();
        $prefix = azure_voice_live::get_provider_moodleform_element_prefix();
        form::mock_submit([
            'id' => $feature->get_id(),
            'provider_id_' . live_conversation::class => '-1',
            $prefix . 'model' => $model,
            $prefix . 'transcription_model' => $submitted,
        ]);
        try {
            (new manage_features($factory))->action('edit');
            $this->fail('Saving the feature should redirect to the feature list.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('redirecterrordetected', $exception->errorcode);
        }

        $saved = $features->action()->repository()
            ->get_by_feature_id_and_action_interface($feature->get_id(), live_conversation::class);
        $settings = json_decode($saved->get_settings_json(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($submitted === '' ? null : $submitted, $settings['transcription_model'] ?? null);
        [, $config] = $features->provider_resolver($factory, $feature)->get_provider_and_config(live_conversation::class);
        $this->assertSame($expected, $config['transcription_model']);
        $this->assertInstanceOf(live_conversation::class, $features->handler($feature)->resolve_live_conversation());
    }

    private function create_feature_with_override(factory $factory, ?string $settings): \local_mxaimanager\app\ai\feature\entity
    {
        $features = $factory->ai()->feature();
        $feature = $features->entity()
            ->set_component('local_mxaimanager')
            ->set_name_identifier('live_conversation')
            ->set_description_identifier('pluginname');
        $feature->set_id($features->repository()->insert($feature));
        $features->action()->repository()->insert($features->action()->entity()
            ->set_feature_id($feature->get_id())
            ->set_action_interface(live_conversation::class)
            ->set_provider_id(-1)
            ->set_settings_json($settings));
        return $feature;
    }
}
