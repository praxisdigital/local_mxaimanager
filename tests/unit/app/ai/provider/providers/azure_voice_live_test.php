<?php

namespace local_mxaimanager\unit\app\ai\provider\providers;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\providers\azure_voice_live;
use local_mxaimanager\app\ai\provider\providers\interfaces\live_conversation_opening_audio;
use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;
use local_mxaimanager\app\exceptions\invalid_provider_instance_response;
use local_mxaimanager\app\factory;

class azure_voice_live_test extends \base_testcase
{
    private const OFFER = "v=0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\n";
    private const API_KEY = 'synthetic-test-key';
    private const SIGNALING_OPTIONS = [
        'CURLOPT_FOLLOWLOCATION' => false,
        'CURLOPT_CONNECTTIMEOUT' => 5,
        'CURLOPT_TIMEOUT' => 15,
        'CURLOPT_SSL_VERIFYPEER' => true,
        'CURLOPT_SSL_VERIFYHOST' => 2,
    ];

    private function provider(factory $factory, array $config = []): azure_voice_live
    {
        return new azure_voice_live($factory, $config + [
            'endpoint' => 'https://resource.services.ai.azure.com', 'api_key' => self::API_KEY,
        ]);
    }

    private function provider_expecting_diagnostic(\curl $curl, string $message): azure_voice_live
    {
        $factory = $this->createMock(factory::class);
        $factory->method('curl')->willReturn($curl);
        $provider = $this->getMockBuilder(azure_voice_live::class)
            ->setConstructorArgs([$factory, ['endpoint' => 'https://resource.services.ai.azure.com', 'api_key' => self::API_KEY]])
            ->onlyMethods(['write_signaling_diagnostic'])->getMock();
        $provider->expects($this->once())->method('write_signaling_diagnostic')->with($message);
        return $provider;
    }

    public function test_endpoint_validation(): void
    {
        foreach (['https://resource.services.ai.azure.com', 'https://resource.cognitiveservices.azure.com/',
                'https://swedencentral.api.cognitive.microsoft.com', 'https://swedencentral.api.cognitive.microsoft.com/'] as $url) {
            $this->assertTrue(azure_voice_live::valid_endpoint($url));
        }
        foreach (['http://resource.services.ai.azure.com', 'https://resource.services.ai.azure.com.evil.test',
                'https://user@resource.services.ai.azure.com', 'https://resource.services.ai.azure.com:443',
                'https://resource.services.ai.azure.com/path', 'https://127.0.0.1',
                'http://swedencentral.api.cognitive.microsoft.com', 'https://swedencentral.api.cognitive.microsoft.com/path',
                'https://swedencentral.api.cognitive.microsoft.com?query=1',
                'https://swedencentral.api.cognitive.microsoft.com#fragment',
                'https://swedencentral.api.cognitive.microsoft.com:443',
                'https://user:password@swedencentral.api.cognitive.microsoft.com',
                'https://swedencentral.api.cognitive.microsoft.com.evil.test',
                'https://sub.swedencentral.api.cognitive.microsoft.com',
                'https://swedencentral.api.cognitive.microsoft.com..',
                'https://swedencentral-api.cognitive.microsoft.com'] as $url) {
            $this->assertFalse(azure_voice_live::valid_endpoint($url));
        }
    }

    public function test_regional_signaling_uses_configured_api_key(): void
    {
        $curl = $this->createMock(\curl::class);
        $factory = $this->createMock(factory::class);
        $factory->method('curl')->willReturn($curl);
        $curl->expects($this->once())->method('setHeader')->with([
            'api-key: synthetic-stored-key', 'Accept: application/sdp',
        ]);
        $curl->expects($this->once())->method('post')->with(
            'https://swedencentral.api.cognitive.microsoft.com/voice-live/realtime/calls?api-version=2026-07-15&model=gpt-4.1-mini',
            $this->callback(function ($fields) {
                $session = json_decode($fields['session'], true, 512, JSON_THROW_ON_ERROR);
                return $fields['sdp'] === self::OFFER && $session['instructions'] === 'Instructions' &&
                    $session['voice']['name'] === azure_voice_live::DEFAULT_VOICE;
            }),
            self::SIGNALING_OPTIONS
        )->willReturn(self::OFFER);
        $curl->method('get_info')->willReturn(['http_code' => 201]);
        $curl->method('get_errno')->willReturn(0);
        $provider = $this->provider($factory, [
            'endpoint' => 'https://swedencentral.api.cognitive.microsoft.com/',
            'api_key' => 'synthetic-stored-key',
        ]);
        $this->assertSame(self::OFFER, $provider->open_live_conversation(self::OFFER, 'Instructions', '', 1));
    }

    public function test_missing_key_is_rejected_even_when_old_environment_key_is_set(): void
    {
        $envname = 'AZURE_VOICE_LIVE_KEY';
        $previous = getenv($envname);
        putenv($envname . '=synthetic-default-env-key');
        try {
            $factory = $this->createMock(factory::class);
            try {
                new azure_voice_live($factory, ['endpoint' => 'https://resource.services.ai.azure.com']);
                $this->fail('Missing API key accepted');
            } catch (invalid_provider_instance_configuration $e) {
                $this->assertStringNotContainsString('synthetic-default-env-key', $e->getMessage());
            }
        } finally {
            putenv($envname . ($previous === false ? '' : '=' . $previous));
        }
    }

    public function test_signaling_sends_expected_multipart_session(): void
    {
        $curl = $this->createMock(\curl::class);
        $factory = $this->createMock(factory::class);
        $factory->method('curl')->willReturn($curl);
        $curl->expects($this->once())->method('setHeader')->with(['api-key: ' . self::API_KEY, 'Accept: application/sdp']);
        $curl->expects($this->once())->method('post')->with(
            'https://resource.services.ai.azure.com/voice-live/realtime/calls?api-version=2026-07-15&model=gpt-4.1-mini',
            $this->callback(function ($fields) {
                $session = json_decode($fields['session'], true, 512, JSON_THROW_ON_ERROR);
                return $fields['sdp'] === self::OFFER &&
                    $session['instructions'] === "Instructions\n\nFor your first response only, say this opening line verbatim, then wait for the learner:\nHello" &&
                    $session['voice'] === ['type' => 'azure-standard', 'name' => azure_voice_live::DEFAULT_VOICE, 'rate' => '1.50'] &&
                    $session['input_audio_transcription'] === ['model' => 'azure-speech', 'language' => 'da-DK'] &&
                    $session['turn_detection'] === ['type' => 'server_vad', 'silence_duration_ms' => 500, 'auto_truncate' => true];
            }),
            self::SIGNALING_OPTIONS
        )->willReturn(self::OFFER);
        $curl->method('get_info')->willReturn(['http_code' => 201]);
        $curl->method('get_errno')->willReturn(0);
        $this->assertSame(self::OFFER, $this->provider($factory)->open_live_conversation(self::OFFER, 'Instructions', 'Hello', 2));
    }

    public function test_missing_credential_and_bad_configuration(): void
    {
        $factory = $this->createMock(factory::class);
        foreach ([['api_key' => null], ['api_key' => ''], ['api_key' => 'synthetic invalid key'],
                ['api_key' => "synthetic-key\r\nheader: injected"], ['api_key' => str_repeat('x', 513)],
                ['api_key' => ['not-a-string']], ['endpoint' => 'https://evil.test'],
                ['voice' => 'voice"'], ['silence_ms' => 299.9], ['silence_ms' => -1], ['model' => 'bad/model']] as $config) {
            try {
                $this->provider($factory, $config);
                $this->fail('Invalid configuration accepted');
            } catch (invalid_provider_instance_configuration $e) {
                $this->assertStringNotContainsString(self::API_KEY, $e->getMessage());
                if (isset($config['api_key']) && is_string($config['api_key']) && $config['api_key'] !== '') {
                    $this->assertStringNotContainsString($config['api_key'], $e->getMessage());
                }
            }
        }
    }

    public function test_opening_audio_routes_and_sends_escaped_ssml(): void
    {
        $cases = [
            ['https://swedencentral.api.cognitive.microsoft.com/',
                'https://swedencentral.tts.speech.microsoft.com/cognitiveservices/v1', 0.1, '-50%'],
            ['https://Resource.services.ai.azure.com',
                'https://resource.cognitiveservices.azure.com/tts/cognitiveservices/v1', 1.234, '+23%'],
            ['https://resource.cognitiveservices.azure.com/',
                'https://resource.cognitiveservices.azure.com/tts/cognitiveservices/v1', 9, '+50%'],
        ];
        foreach ($cases as [$endpoint, $url, $speed, $rate]) {
            $curl = $this->createMock(\curl::class);
            $factory = $this->createMock(factory::class);
            $factory->method('curl')->willReturn($curl);
            $curl->expects($this->once())->method('setHeader')->with([
                'Ocp-Apim-Subscription-Key: synthetic-stored-key',
                'Content-Type: application/ssml+xml',
                'X-Microsoft-OutputFormat: audio-24khz-48kbitrate-mono-mp3',
                'Accept: audio/mpeg',
            ]);
            $requestssml = null;
            $curl->expects($this->once())->method('post')->willReturnCallback(
                function ($actualurl, $ssml, $options) use ($url, &$requestssml) {
                    $this->assertSame($url, $actualurl);
                    $requestssml = $ssml;
                    $this->assertFalse($options['CURLOPT_FOLLOWLOCATION']);
                    $this->assertSame(5, $options['CURLOPT_CONNECTTIMEOUT']);
                    $this->assertSame(15, $options['CURLOPT_TIMEOUT']);
                    $this->assertTrue($options['CURLOPT_SSL_VERIFYPEER']);
                    $this->assertSame(2, $options['CURLOPT_SSL_VERIFYHOST']);
                    $this->assertFalse($options['CURLOPT_VERBOSE']);
                    $this->assertSame(128, $options['CURLOPT_WRITEFUNCTION'](null, 'ID3' . str_repeat('x', 125)));
                    return '';
                }
            );
            $curl->method('get_info')->willReturn(['http_code' => 200, 'content_type' => 'audio/mpeg']);
            $curl->method('get_errno')->willReturn(0);
            $provider = $this->provider($factory, [
                'endpoint' => $endpoint, 'voice' => 'da-DK-JeppeNeural',
                'api_key' => 'synthetic-stored-key',
            ]);
            $this->assertInstanceOf(live_conversation_opening_audio::class, $provider);
            $this->assertSame('ID3' . str_repeat('x', 125),
                $provider->synthesize_opening('Hej & <ven> "ja" \'nej\'', $speed));
            $this->assertSame(
                '<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xml:lang="da-DK">' .
                '<voice name="da-DK-JeppeNeural"><prosody rate="' . $rate . '">' .
                'Hej &amp; &lt;ven&gt; &quot;ja&quot; &apos;nej&apos;</prosody></voice></speak>',
                $requestssml
            );
        }
    }

    public function test_opening_audio_rejects_invalid_input_without_a_request(): void
    {
        $factory = $this->createMock(factory::class);
        $factory->expects($this->never())->method('curl');
        $provider = $this->provider($factory);
        foreach ([['', 1.0], [str_repeat('a', 4001), 1.0], ["bad\0text", 1.0], ["\xff", 1.0],
                ['text', INF], ['text', NAN]] as [$text, $speed]) {
            try {
                $provider->synthesize_opening($text, $speed);
                $this->fail('Invalid opening accepted');
            } catch (invalid_provider_instance_configuration $e) {
                $this->assertSame('Invalid opening audio request', $e->getMessage());
            }
        }
    }

    public function test_opening_audio_rejects_failed_and_abnormal_responses(): void
    {
        $cases = [
            [400, 'audio/mpeg', 0, 'ID3' . str_repeat('x', 125), false],
            [302, 'audio/mpeg', 0, 'ID3' . str_repeat('x', 125), false],
            [200, 'text/plain', 0, 'ID3' . str_repeat('x', 125), false],
            [200, 'audio/mpeg', 0, str_repeat('secret response body', 8), false],
            [200, 'audio/mpeg', 0, '', false],
            [200, 'audio/mpeg', 0, 'ID3short', false],
            [200, 'audio/mpeg', 7, 'ID3' . str_repeat('x', 125), false],
            [200, 'audio/mpeg', 0, 'ID3' . str_repeat('x', 125), true],
        ];
        foreach ($cases as [$status, $type, $errno, $body, $oversized]) {
            $curl = $this->createMock(\curl::class);
            $factory = $this->createMock(factory::class);
            $factory->method('curl')->willReturn($curl);
            $curl->method('post')->willReturnCallback(function ($url, $ssml, $options) use ($body, $oversized) {
                $options['CURLOPT_WRITEFUNCTION'](null, $body);
                if ($oversized) {
                    $this->assertSame(0, $options['CURLOPT_WRITEFUNCTION'](null, str_repeat('x', 2097152)));
                }
                return '';
            });
            $curl->method('get_info')->willReturn(['http_code' => $status, 'content_type' => $type]);
            $curl->method('get_errno')->willReturn($errno);
            try {
                $this->provider($factory)->synthesize_opening('private text', 1.0);
                $this->fail('Invalid response accepted');
            } catch (invalid_provider_instance_response $e) {
                $this->assertSame('Azure opening audio synthesis failed', $e->getMessage());
            }
        }
    }

    public function test_opening_audio_accepts_mpeg_frame_and_hides_transport_errors(): void
    {
        $curl = $this->createMock(\curl::class);
        $factory = $this->createMock(factory::class);
        $factory->method('curl')->willReturn($curl);
        $frame = "\xff\xf3" . str_repeat('x', 126);
        $curl->method('post')->willReturnCallback(function ($url, $ssml, $options) use ($frame) {
            $options['CURLOPT_WRITEFUNCTION'](null, $frame);
            return '';
        });
        $curl->method('get_info')->willReturn(['http_code' => 200, 'content_type' => 'audio/mpeg; charset=binary']);
        $curl->method('get_errno')->willReturn(0);
        $this->assertSame($frame, $this->provider($factory)->synthesize_opening('Hej', 1));

        $failedcurl = $this->createMock(\curl::class);
        $failedfactory = $this->createMock(factory::class);
        $failedfactory->method('curl')->willReturn($failedcurl);
        $failedcurl->method('post')->willThrowException(new \RuntimeException('private text and ' . self::API_KEY));
        try {
            $this->provider($failedfactory)->synthesize_opening('private text', 1);
            $this->fail('Transport error accepted');
        } catch (invalid_provider_instance_response $e) {
            $this->assertSame('Azure opening audio synthesis failed', $e->getMessage());
        }
    }

    public function test_http_failure_logs_only_safe_metadata(): void
    {
        $curl = $this->createMock(\curl::class);
        $curl->method('post')->willReturn(json_encode([
            'error' => ['code' => 'invalid_request_error', 'message' => 'Private instructions and ' . self::API_KEY],
            'sdp' => self::OFFER,
        ], JSON_THROW_ON_ERROR));
        $curl->method('get_info')->willReturn(['http_code' => 400]);
        $curl->method('get_errno')->willReturn(0);
        $curl->method('getResponse')->willReturn([
            'Apim-Request-Id' => 'request-123',
            'Set-Cookie' => 'private-cookie',
        ]);
        $provider = $this->provider_expecting_diagnostic(
            $curl,
            '[local_mxaimanager] Azure Voice Live signaling failed: model=gpt-4.1-mini reason=unexpected_status' .
            ' http_status=400 curl_errno=0 azure_error_code=invalid_request_error azure_request_id=request-123'
        );
        $this->expectException(invalid_provider_instance_response::class);
        $this->expectExceptionMessage('Azure Voice Live connection failed');
        $provider->open_live_conversation(self::OFFER, 'Private instructions', 'Private opening', 1);
    }

    public function test_http_failure_ignores_unsafe_codes_and_request_ids(): void
    {
        $curl = $this->createMock(\curl::class);
        $curl->method('post')->willReturn(json_encode(['error' => ['code' => self::API_KEY]], JSON_THROW_ON_ERROR));
        $curl->method('get_info')->willReturn(['http_code' => 401]);
        $curl->method('getResponse')->willReturn(['X-Ms-Request-Id' => "bad\r\nprivate header"]);
        $provider = $this->provider_expecting_diagnostic(
            $curl,
            '[local_mxaimanager] Azure Voice Live signaling failed: model=gpt-4.1-mini reason=unexpected_status' .
            ' http_status=401 curl_errno=0'
        );

        $this->expectException(invalid_provider_instance_response::class);
        $this->expectExceptionMessage('Azure Voice Live connection failed');
        $provider->open_live_conversation(self::OFFER, 'Private instructions', '', 1);
    }

    public function test_transport_failure_logs_curl_number_not_error_text(): void
    {
        $curl = $this->createMock(\curl::class);
        $curl->method('post')->willReturn('private transport error');
        $curl->method('get_info')->willReturn(['http_code' => 0]);
        $curl->method('get_errno')->willReturn(28);
        $provider = $this->provider_expecting_diagnostic(
            $curl,
            '[local_mxaimanager] Azure Voice Live signaling failed: model=gpt-4.1-mini reason=transport_error' .
            ' http_status=0 curl_errno=28'
        );

        $this->expectException(invalid_provider_instance_response::class);
        $this->expectExceptionMessage('Azure Voice Live connection failed');
        $provider->open_live_conversation(self::OFFER, 'Private instructions', '', 1);
    }

    public function test_request_exception_logs_reason_without_exception_details(): void
    {
        $curl = $this->createMock(\curl::class);
        $curl->method('post')->willThrowException(new \RuntimeException('Private instructions and ' . self::API_KEY));
        $provider = $this->provider_expecting_diagnostic(
            $curl,
            '[local_mxaimanager] Azure Voice Live signaling failed: model=gpt-4.1-mini reason=request_exception' .
            ' http_status=0 curl_errno=0'
        );

        $this->expectException(invalid_provider_instance_response::class);
        $this->expectExceptionMessage('Azure Voice Live connection failed');
        $provider->open_live_conversation(self::OFFER, 'Private instructions', '', 1);
    }

    public function test_invalid_offer_and_form_fields(): void
    {
        $this->assertFalse(azure_voice_live::valid_offer("v=0\nno audio"));
        $this->assertFalse(azure_voice_live::valid_offer(self::OFFER . "\0"));
        $this->assertSame([], azure_voice_live::validate_voice_fields(['p_model' => '', 'p_voice' => '', 'p_silence_ms' => ''], 'p_', true));
        $this->assertCount(3, azure_voice_live::validate_voice_fields(['p_model' => '/', 'p_voice' => '<', 'p_silence_ms' => '1.5'], 'p_', true));
        $provider = $this->provider($this->createMock(factory::class));
        $this->expectException(invalid_provider_instance_configuration::class);
        $provider->open_live_conversation('invalid', '', '', 1);
    }

    public function test_incompatible_transcription_is_rejected_for_feature_override_and_runtime(): void
    {
        $prefix = azure_voice_live::get_provider_moodleform_element_prefix();
        $data = [$prefix . 'model' => 'gpt-realtime'];
        $this->assertSame([], azure_voice_live::validate_action_voice_fields($data, []));
        $this->assertArrayHasKey(
            $prefix . 'transcription_model',
            azure_voice_live::validate_action_voice_fields($data, ['transcription_model' => 'azure-speech'])
        );
        $this->assertSame([], azure_voice_live::validate_action_voice_fields($data, ['transcription_model' => 'mai-transcribe-2']));
        $this->assertArrayHasKey(
            $prefix . 'transcription_model',
            azure_voice_live::validate_action_voice_fields(
                $data + [$prefix . 'transcription_model' => 'azure-speech'],
                ['transcription_model' => 'mai-transcribe-2']
            )
        );
        $factory = $this->createMock(factory::class);
        $factory->expects($this->never())->method('curl');
        $this->expectException(invalid_provider_instance_configuration::class);
        $this->provider($factory, ['model' => 'gpt-realtime-mini', 'transcription_model' => 'azure-speech']);
    }
}
