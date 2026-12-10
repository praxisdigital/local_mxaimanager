<?php

namespace local_mxaimanager\integration\output\manage_providers;

use local_mxaimanager\app\ai\provider\entity;
use local_mxaimanager\app\ai\provider\providers\azure_voice_live;
use local_mxaimanager\app\controller\manage_providers;
use local_mxaimanager\app\factory;
use local_mxaimanager\output\manage_providers\form;
use PHPUnit\Framework\Attributes\CoversClass;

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
            $prefix . 'voice' => azure_voice_live::DEFAULT_VOICE,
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

    public function test_selected_model_is_saved_and_used_for_signaling(): void {
        $this->resetAfterTest();
        $endpoint = 'https://resource.services.ai.azure.com';
        $model = 'gpt-4.1-nano';
        $offer = "v=0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\n";

        $curl = $this->createMock(\curl::class);
        $factory = $this->getMockBuilder(factory::class)->onlyMethods(['curl'])->getMock();
        $factory->method('curl')->willReturn($curl);
        $curl->expects($this->once())->method('post')->with(
            $endpoint . '/voice-live/realtime/calls?api-version=2026-07-15&model=' . $model,
            $this->callback(static function (array $fields) use ($offer): bool {
                $session = json_decode($fields['session'], true, 512, JSON_THROW_ON_ERROR);
                return $fields['sdp'] === $offer &&
                    $session['input_audio_transcription'] === ['model' => 'azure-speech', 'language' => 'da-DK'];
            }),
        )->willReturn($offer);
        $curl->method('get_info')->willReturn(['http_code' => 201]);
        $curl->method('get_errno')->willReturn(0);

        $this->mock_provider_submission($endpoint, self::SYNTHETIC_KEY, $model, set_as_default: true);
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

        $feature = $ai->feature()->entity()->set_id(7654323);
        $provider = $ai->feature()->handler($feature)->resolve_live_conversation();
        $this->assertInstanceOf(azure_voice_live::class, $provider);
        $this->assertSame($offer, $provider->open_live_conversation($offer, 'Speak Danish', '', 1.0));
    }

    public function test_edit_form_displays_the_saved_key_in_a_text_field(): void {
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
        $field = azure_voice_live::get_provider_moodleform_element_prefix() . 'api_key';
        $input = new \DOMDocument();
        $input->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($input);
        $this->assertSame(self::SYNTHETIC_KEY, $xpath->evaluate("string(//input[@type='text' and @name='{$field}']/@value)"));
    }

    public function test_form_requires_an_api_key(): void {
        $this->resetAfterTest();
        $form = $this->submit_form('https://swedencentral.api.cognitive.microsoft.com/', '');
        $this->assertFalse($form->is_validated());
    }

    public function test_failed_validation_keeps_the_entered_key_in_the_form(): void {
        $this->resetAfterTest();
        $form = $this->submit_form('https://swedencentral.api.cognitive.microsoft.com.invalid.example/');
        $this->assertFalse($form->is_validated());
        $html = $form->render();
        $this->assertStringContainsString('value="' . self::SYNTHETIC_KEY . '"', $html);
    }
}
