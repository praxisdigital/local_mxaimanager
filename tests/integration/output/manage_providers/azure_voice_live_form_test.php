<?php

namespace local_mxaimanager\integration\output\manage_providers;

use local_mxaimanager\app\ai\provider\entity;
use local_mxaimanager\app\ai\provider\providers\azure_voice_live;
use local_mxaimanager\app\ai\provider\providers\nebius;
use local_mxaimanager\app\controller\manage_providers;
use local_mxaimanager\app\factory;
use local_mxaimanager\output\manage_providers\form;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

#[CoversClass(form::class)]
final class azure_voice_live_form_test extends \advanced_testcase {
    private const SYNTHETIC_KEY = 'synthetic-key-for-form-integration-only';
    private const NAME = 'Azure Voice Live form test';

    private function mock_provider_submission(
        string $endpoint,
        string $key,
        string $model = azure_voice_live::DEFAULT_MODEL,
        bool $set_as_default = false,
        string $transcription_model = '',
        string $voice = azure_voice_live::DEFAULT_VOICE,
    ): void {
        global $PAGE;
        $this->setAdminUser();
        $url = new \moodle_url('/local/mxaimanager/view.php', ['view' => 'manage_providers', 'action' => 'add']);
        $PAGE->set_context(\context_system::instance());
        $PAGE->set_url($url);
        $prefix = azure_voice_live::get_provider_moodleform_element_prefix();
        form::mock_submit([
            'name' => self::NAME,
            'classname' => azure_voice_live::class,
            'set_as_default' => (int) $set_as_default,
            $prefix . 'endpoint' => $endpoint,
            $prefix . 'api_key' => $key,
            $prefix . 'model' => $model,
            $prefix . 'voice' => $voice,
            $prefix . 'transcription_model' => $transcription_model,
            $prefix . 'silence_ms' => (string) azure_voice_live::DEFAULT_SILENCE,
        ]);
    }

    /** Simulate the provider form submitted by an administrator. */
    private function submit_form(string $endpoint, string $key = self::SYNTHETIC_KEY): form {
        global $PAGE;
        $this->mock_provider_submission($endpoint, $key);
        return new form(factory::make(), $PAGE->url, show_set_as_default: true);
    }

    public function test_form_accepts_regional_endpoint_and_pasted_key(): void {
        $this->resetAfterTest();
        $endpoint = 'https://swedencentral.api.cognitive.microsoft.com/';
        $form = $this->submit_form($endpoint);
        $this->assertTrue($form->is_validated());
        $data = $form->get_data();
        $prefix = azure_voice_live::get_provider_moodleform_element_prefix();
        $this->assertSame($endpoint, $data->{$prefix . 'endpoint'});
        $this->assertSame(self::SYNTHETIC_KEY, $data->{$prefix . 'api_key'});
    }

    public static function voice_settings(): array {
        return [
            'recommended keeps Azure Speech for GPT-4.1' => ['gpt-4.1-nano', '', 'azure-speech', 'da-DK'],
            'manual MAI overrides the default' => ['gpt-4.1-nano', 'mai-transcribe-2', 'mai-transcribe-2', 'da'],
            'recommended uses MAI for GPT Realtime' => ['gpt-realtime', '', 'mai-transcribe-2', 'da'],
        ];
    }

    #[DataProvider('voice_settings')]
    public function test_selected_model_is_saved_and_used_for_signaling(
        string $model,
        string $transcription_model,
        string $expected_transcription,
        string $expected_language,
    ): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $endpoint = 'https://resource.services.ai.azure.com';
        $voice = 'da-DK-Christel:DragonHDLatestNeural';
        $offer = "v=0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\n";

        $curl = $this->createMock(\curl::class);
        $factory = $this->getMockBuilder(factory::class)->onlyMethods(['curl'])->getMock();
        $factory->method('curl')->willReturn($curl);
        $curl->expects($this->once())->method('post')->with(
            $endpoint . '/voice-live/realtime/calls?api-version=2026-07-15&model=' . $model,
            $this->callback(static function (array $fields) use ($offer, $voice, $expected_transcription, $expected_language): bool {
                $session = json_decode($fields['session'], true, 512, JSON_THROW_ON_ERROR);
                return $fields['sdp'] === $offer && $session['voice']['name'] === $voice &&
                    $session['input_audio_transcription'] === ['model' => $expected_transcription, 'language' => $expected_language];
            }),
        )->willReturn($offer);
        $curl->method('get_info')->willReturn(['http_code' => 201]);
        $curl->method('get_errno')->willReturn(0);

        $this->mock_provider_submission($endpoint, self::SYNTHETIC_KEY, $model, true, $transcription_model, $voice);
        try {
            (new manage_providers($factory))->action('add');
            $this->fail('Saving the provider should redirect to the provider list.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('redirecterrordetected', $exception->errorcode);
        }

        $ai = $factory->ai();
        $stored = $ai->provider()->repository()->get_by_name(self::NAME);
        $settings = json_decode($stored->get_config_json(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($model, $settings['model']);
        $this->assertSame($voice, $settings['voice']);
        $this->assertSame($transcription_model, $settings['transcription_model']);

        $feature = $ai->feature()->entity()->set_id(7654323);
        $provider = $ai->feature()->handler($feature)->resolve_live_conversation();
        $this->assertInstanceOf(azure_voice_live::class, $provider);
        $this->assertSame($offer, $provider->open_live_conversation($offer, 'Speak Danish', '', 1.0));
    }

    public function test_form_rejects_an_incompatible_transcription_model(): void {
        global $PAGE;

        $this->resetAfterTest();
        $this->mock_provider_submission('https://resource.services.ai.azure.com', self::SYNTHETIC_KEY, 'gpt-realtime',
            transcription_model: 'azure-speech');
        $form = new form(factory::make(), $PAGE->url, show_set_as_default: true);

        $this->assertFalse($form->is_validated());
        $this->assertStringContainsString(get_string('azure_live_incompatible_transcription', 'local_mxaimanager'), $form->render());
    }

    public function test_edit_form_displays_the_saved_key_and_voice_settings_help(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $url = new \moodle_url('/local/mxaimanager/view.php', ['view' => 'manage_providers', 'action' => 'edit', 'id' => 1]);
        $PAGE->set_context(\context_system::instance());
        $PAGE->set_url($url);
        $config = [
            'endpoint' => 'https://swedencentral.api.cognitive.microsoft.com/',
            'api_key' => self::SYNTHETIC_KEY,
        ];
        $provider = (new entity())
            ->set_name('Azure Voice Live form test')
            ->set_classname(azure_voice_live::class)
            ->set_config_json(json_encode($config, JSON_THROW_ON_ERROR));
        $form = new form(factory::make(), $url, $provider);
        $html = $form->render();
        $prefix = azure_voice_live::get_provider_moodleform_element_prefix();
        $input = new \DOMDocument();
        $input->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($input);
        $this->assertCount(0, $xpath->query("//select[@name='classname' or @name='id_classname']"));
        $this->assertStringContainsString('Azure Voice Live', $html);
        $this->assertSame(self::SYNTHETIC_KEY, $xpath->evaluate("string(//input[@type='text' and @name='{$prefix}api_key']/@value)"));
        foreach (['model', 'voice'] as $name) {
            $this->assertStringContainsString(get_string("azure_live_{$name}_help", 'local_mxaimanager'), $xpath->evaluate(
                "string(//input[@name='{$prefix}{$name}']/ancestor::div[contains(@class, ' fitem')][1]" .
                "//a[@data-bs-toggle='popover']/@data-bs-content)"
            ));
        }
    }

    public function test_form_requires_an_api_key(): void {
        $this->resetAfterTest();
        $form = $this->submit_form('https://swedencentral.api.cognitive.microsoft.com/', '');
        $this->assertFalse($form->is_validated());
    }

    public function test_provider_type_is_immutable_but_settings_can_be_updated(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $factory = factory::make();
        $repository = $factory->ai()->provider()->repository();
        $provider = $factory->ai()->provider()->entity()->set_name(self::NAME)->set_classname(azure_voice_live::class)
            ->set_timecreated(time())->set_timemodified(time());
        $id = $repository->insert($provider);

        $this->mock_provider_submission('https://resource.services.ai.azure.com', self::SYNTHETIC_KEY);
        $PAGE->set_url('/local/mxaimanager/view.php', ['view' => 'manage_providers', 'action' => 'edit', 'id' => $id]);
        $_POST['id'] = $id;
        unset($_POST['classname']);
        try {
            (new manage_providers($factory))->action('edit');
            $this->fail('Saving editable settings must redirect to the provider list.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('redirecterrordetected', $exception->errorcode);
        }

        $stored = $repository->get_by_id($id);
        $this->assertSame(azure_voice_live::class, $stored->get_classname());
        $this->assertSame('https://resource.services.ai.azure.com', json_decode($stored->get_config_json(), true)['endpoint']);
        try {
            $repository->update($stored->set_classname(nebius::class));
            $this->fail('An existing provider must keep its original type.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('provider_type_fixed', $exception->errorcode);
        }
        $this->assertSame(azure_voice_live::class, $repository->get_by_id($id)->get_classname());
    }

    public function test_failed_validation_keeps_the_entered_key_in_the_form(): void {
        $this->resetAfterTest();
        $form = $this->submit_form('https://swedencentral.api.cognitive.microsoft.com.invalid.example/');
        $this->assertFalse($form->is_validated());
        $html = $form->render();
        $this->assertStringContainsString('value="' . self::SYNTHETIC_KEY . '"', $html);
    }
}
