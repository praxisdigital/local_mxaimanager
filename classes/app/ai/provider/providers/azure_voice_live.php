<?php

namespace local_mxaimanager\app\ai\provider\providers;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;
use local_mxaimanager\app\exceptions\invalid_provider_instance_response;
use local_mxaimanager\app\factory as base_factory;

/** Azure Voice Live signaling; no conversation payload is persisted or logged. */
class azure_voice_live extends provider implements interfaces\live_conversation_opening_audio
{
    public const DEFAULT_MODEL = 'gpt-4.1-mini';
    public const DEFAULT_VOICE = 'da-DK-ChristelNeural';
    public const DEFAULT_SILENCE = 500;
    public const AUTOMATIC_TRANSCRIPTION_OVERRIDE = 'automatic';
    private const TRANSCRIPTION_LANGUAGES = ['azure-speech' => 'da-DK', 'mai-transcribe-2' => 'da'];
    private const MODEL_MAX_LENGTH = 80;
    private const VOICE_MAX_LENGTH = 128;
    private const API_VERSION = '2026-07-15';
    private const MAX_OPENING_BYTES = 4000;
    private const MAX_OPENING_AUDIO_BYTES = 2097152;
    private const MAX_ERROR_JSON_BYTES = 16384;

    private string $endpoint;
    private string $key;
    private string $model;
    private string $voice;
    private int $silence;
    /** @var array{model: string, language: string} */
    private array $transcription;

    public function __construct(base_factory $base_factory, #[\SensitiveParameter] array $json_config)
    {
        $this->base_factory = $base_factory;
        $endpoint = $json_config['endpoint'] ?? '';
        $key = $json_config['api_key'] ?? '';
        $model = $json_config['model'] ?? self::DEFAULT_MODEL;
        $voice = $json_config['voice'] ?? self::DEFAULT_VOICE;
        $silence = $json_config['silence_ms'] ?? self::DEFAULT_SILENCE;
        $transcription = $json_config['transcription_model'] ?? '';
        if (!is_string($endpoint) || !self::valid_endpoint($endpoint) || !is_string($model) ||
                !self::valid_model($model) || !is_string($voice) || !self::valid_voice($voice) ||
                !self::valid_silence($silence)) {
            throw new invalid_provider_instance_configuration('Invalid Azure Voice Live configuration');
        }
        if (!self::valid_key($key)) {
            throw new invalid_provider_instance_configuration('Azure Voice Live credential is not available');
        }
        if (!self::valid_transcription_model($transcription)) {
            throw new invalid_provider_instance_configuration(
                get_string('azure_live_invalid_transcription_model', 'local_mxaimanager')
            );
        }
        if (!self::supports_transcription($model, $transcription)) {
            throw new invalid_provider_instance_configuration(
                get_string('azure_live_incompatible_transcription', 'local_mxaimanager')
            );
        }
        $transcription = self::resolve_transcription_model($model, $transcription);
        $this->endpoint = $endpoint;
        $this->key = $key;
        $this->model = $model;
        $this->voice = $voice;
        $this->silence = (int) $silence;
        $this->transcription = ['model' => $transcription, 'language' => self::TRANSCRIPTION_LANGUAGES[$transcription]];
    }

    public static function valid_endpoint(string $endpoint): bool
    {
        $azurehost = '(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.(?:services\.ai|cognitiveservices)\.azure\.com' .
            '|[a-z0-9]{2,40}\.api\.cognitive\.microsoft\.com)';
        return preg_match('~\Ahttps://' . $azurehost . '/?\z~i', $endpoint) === 1;
    }

    public static function valid_model(string $model): bool
    {
        return strlen($model) <= self::MODEL_MAX_LENGTH && preg_match('/\A[a-z0-9][a-z0-9._-]*\z/i', $model) === 1;
    }

    private static function valid_voice(string $voice): bool
    {
        return strlen($voice) <= self::VOICE_MAX_LENGTH && preg_match('/\A[a-z0-9][a-z0-9._:-]*\z/i', $voice) === 1;
    }

    private static function valid_transcription_model(mixed $transcription): bool
    {
        return is_string($transcription) && ($transcription === '' || isset(self::TRANSCRIPTION_LANGUAGES[$transcription]));
    }

    private static function resolve_transcription_model(string $model, string $transcription): string
    {
        if ($transcription !== '') {
            return $transcription;
        }
        $model = strtolower($model);
        return $model === 'gpt-realtime' || str_starts_with($model, 'gpt-realtime-') ? 'mai-transcribe-2' : 'azure-speech';
    }

    /** Reject known incompatibilities for this API version without allowlisting conversation model IDs. */
    private static function supports_transcription(string $model, string $transcription): bool
    {
        $transcription = self::resolve_transcription_model($model, $transcription);
        return match (strtolower($model)) {
            'gpt-realtime', 'gpt-realtime-mini' => $transcription === 'mai-transcribe-2',
            'phi4-mm-realtime' => $transcription === 'azure-speech',
            default => true,
        };
    }

    private static function valid_key(mixed $key): bool
    {
        return is_string($key) && preg_match('/\A[!-~]{1,512}\z/', $key) === 1;
    }

    public static function valid_silence(mixed $silence): bool
    {
        return (is_int($silence) || (is_string($silence) && preg_match('/\A[0-9]+\z/', $silence))) &&
            (int)$silence >= 0;
    }

    public static function valid_offer(string $sdp): bool
    {
        return strlen($sdp) <= 65536 && !str_contains($sdp, "\0") &&
            preg_match('/\Av=0\r?\n/', $sdp) === 1 && preg_match('/^m=audio /m', $sdp) === 1;
    }

    /** Add provider defaults or optional action-level overrides. */
    private static function add_voice_fields(\MoodleQuickForm $mform, string $prefix, bool $override): void
    {
        $attrs = $override ? ['action' => interfaces\live_conversation::class] : [];
        $placeholder = $override ? ['placeholder' => get_string('azure_live_inherit', 'local_mxaimanager')] : [];
        foreach (['model' => self::MODEL_MAX_LENGTH, 'voice' => self::VOICE_MAX_LENGTH] as $name => $maxlength) {
            $field = $prefix . $name;
            $mform->addElement('text', $field, get_string('azure_live_' . $name, 'local_mxaimanager'), $attrs + $placeholder + [
                'maxlength' => $maxlength,
            ]);
            $mform->setType($field, PARAM_RAW_TRIMMED);
            $mform->addHelpButton($field, 'azure_live_' . $name, 'local_mxaimanager');
        }
        $mform->addElement('text', $prefix . 'silence_ms', get_string('azure_live_silence', 'local_mxaimanager'), $attrs);
        $mform->setType($prefix . 'silence_ms', PARAM_RAW_TRIMMED);
        if (!$override) {
            $mform->setDefault($prefix . 'model', self::DEFAULT_MODEL);
            $mform->setDefault($prefix . 'voice', self::DEFAULT_VOICE);
            $mform->setDefault($prefix . 'silence_ms', self::DEFAULT_SILENCE);
        }
        $options = $override ? ['' => get_string('azure_live_inherit', 'local_mxaimanager')] : [];
        $options[$override ? self::AUTOMATIC_TRANSCRIPTION_OVERRIDE : ''] =
            get_string('azure_live_transcription_recommended', 'local_mxaimanager');
        foreach (array_keys(self::TRANSCRIPTION_LANGUAGES) as $model) {
            $options[$model] = $model;
        }
        $mform->addElement('select', $prefix . 'transcription_model',
            get_string('azure_live_transcription_model', 'local_mxaimanager'), $options, $attrs);
        $mform->setDefault($prefix . 'transcription_model', '');
        $mform->addHelpButton($prefix . 'transcription_model', 'azure_live_transcription_model', 'local_mxaimanager');
    }

    public static function moodleform_definition(\MoodleQuickForm $mform, string $element_name_prefix): void
    {
        $mform->addElement('text', $element_name_prefix . 'endpoint', get_string('azure_live_endpoint', 'local_mxaimanager'));
        $mform->setType($element_name_prefix . 'endpoint', PARAM_RAW_TRIMMED);
        $mform->addElement('text', $element_name_prefix . 'api_key', get_string('azure_live_api_key', 'local_mxaimanager'), [
            'maxlength' => 512,
        ]);
        $mform->setType($element_name_prefix . 'api_key', PARAM_RAW_TRIMMED);
        $mform->addHelpButton($element_name_prefix . 'api_key', 'azure_live_api_key', 'local_mxaimanager');
        self::add_voice_fields($mform, $element_name_prefix, false);
    }

    public static function moodleform_validation(array $data, string $element_name_prefix): array
    {
        $errors = self::validate_voice_fields($data, $element_name_prefix, false);
        $transcription_field = $element_name_prefix . 'transcription_model';
        $transcription = $data[$transcription_field] ?? '';
        $model = $data[$element_name_prefix . 'model'] ?? '';
        if (!self::valid_transcription_model($transcription)) {
            $errors[$transcription_field] = get_string('azure_live_invalid_transcription_model', 'local_mxaimanager');
        } else if (!isset($errors[$element_name_prefix . 'model']) && !self::supports_transcription($model, $transcription)) {
            $errors[$transcription_field] = get_string('azure_live_incompatible_transcription', 'local_mxaimanager');
        }
        $endpoint = $data[$element_name_prefix . 'endpoint'] ?? '';
        if (!is_string($endpoint) || !self::valid_endpoint($endpoint)) {
            $errors[$element_name_prefix . 'endpoint'] = get_string('azure_live_invalid_endpoint', 'local_mxaimanager');
        }
        $key = $data[$element_name_prefix . 'api_key'] ?? '';
        if ($key === '') {
            $errors[$element_name_prefix . 'api_key'] = get_string('required');
        } else if (!self::valid_key($key)) {
            $errors[$element_name_prefix . 'api_key'] = get_string('azure_live_invalid_key', 'local_mxaimanager');
        }
        return $errors;
    }

    public static function validate_voice_fields(array $data, string $prefix, bool $optional): array
    {
        $errors = [];
        foreach (['model', 'voice', 'silence_ms'] as $name) {
            $value = $data[$prefix . $name] ?? '';
            if ($optional && ($value === '' || $value === null)) {
                continue;
            }
            $valid = match ($name) {
                'model' => is_string($value) && self::valid_model($value),
                'voice' => is_string($value) && self::valid_voice($value),
                'silence_ms' => self::valid_silence($value),
            };
            if (!$valid) {
                $errors[$prefix . $name] = get_string('azure_live_invalid_' . $name, 'local_mxaimanager');
            }
        }
        return $errors;
    }

    /** Translate the feature's explicit automatic choice to the provider's automatic configuration value. */
    public static function normalize_transcription_override(mixed $transcription): mixed
    {
        return $transcription === self::AUTOMATIC_TRANSCRIPTION_OVERRIDE ? '' : $transcription;
    }

    /** Validate the effective conversation and transcription models for this feature action. */
    public static function validate_action_voice_fields(
        array $data,
        #[\SensitiveParameter] array $provider_config,
    ): array {
        $prefix = self::get_provider_moodleform_element_prefix();
        $errors = self::validate_voice_fields($data, $prefix, true);
        $model_field = $prefix . 'model';
        $model = $data[$model_field] ?? '';
        if ($model === '') {
            $model = $provider_config['model'] ?? self::DEFAULT_MODEL;
        }
        $transcription_field = $prefix . 'transcription_model';
        $override = $data[$transcription_field] ?? '';
        $transcription = $override === ''
            ? ($provider_config['transcription_model'] ?? '')
            : self::normalize_transcription_override($override);
        if (!self::valid_transcription_model($transcription)) {
            $errors[$transcription_field] = get_string('azure_live_invalid_transcription_model', 'local_mxaimanager');
        } else if (!isset($errors[$model_field]) && is_string($model) && self::valid_model($model) &&
                !self::supports_transcription($model, $transcription)) {
            $errors[$transcription_field] = get_string('azure_live_incompatible_transcription', 'local_mxaimanager');
        }
        return $errors;
    }

    public static function action_moodleform_definition(\MoodleQuickForm $mform, string $interface, string $element_name_prefix): void
    {
        if ($interface === interfaces\live_conversation::class) {
            self::add_voice_fields($mform, $element_name_prefix, true);
        }
    }

    /** Synthesize the opening with the selected Azure voice without storing the text or audio. */
    public function synthesize_opening(string $opening, float $speed): string
    {
        if (trim($opening) === '' || strlen($opening) > self::MAX_OPENING_BYTES || !is_finite($speed) ||
                preg_match('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', $opening) !== 0) {
            throw new invalid_provider_instance_configuration('Invalid opening audio request');
        }

        // The constructor has already restricted the endpoint to a single validated Azure hostname.
        $host = strtolower(parse_url($this->endpoint, PHP_URL_HOST));
        $name = explode('.', $host, 2)[0];
        $url = str_ends_with($host, '.api.cognitive.microsoft.com')
            ? 'https://' . $name . '.tts.speech.microsoft.com/cognitiveservices/v1'
            : 'https://' . $name . '.cognitiveservices.azure.com/tts/cognitiveservices/v1';
        $rate = (int) round((max(0.5, min(1.5, $speed)) - 1) * 100);
        $ssml = '<speak version="1.0" xmlns="http://www.w3.org/2001/10/synthesis" xml:lang="da-DK"><voice name="' .
            htmlspecialchars($this->voice, ENT_QUOTES | ENT_XML1, 'UTF-8') . '"><prosody rate="' . sprintf('%+d%%', $rate) . '">' .
            htmlspecialchars($opening, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</prosody></voice></speak>';
        $audio = '';
        $oversized = false;
        try {
            $curl = $this->base_factory->curl();
            $curl->setHeader([
                'Ocp-Apim-Subscription-Key: ' . $this->key,
                'Content-Type: application/ssml+xml',
                'X-Microsoft-OutputFormat: audio-24khz-48kbitrate-mono-mp3',
                'Accept: audio/mpeg',
            ]);
            $result = $curl->post($url, $ssml, [
                'CURLOPT_FOLLOWLOCATION' => false,
                'CURLOPT_CONNECTTIMEOUT' => 5,
                'CURLOPT_TIMEOUT' => 15,
                'CURLOPT_SSL_VERIFYPEER' => true,
                'CURLOPT_SSL_VERIFYHOST' => 2,
                'CURLOPT_VERBOSE' => false,
                'CURLOPT_WRITEFUNCTION' => static function ($handle, string $chunk) use (&$audio, &$oversized): int {
                    if (strlen($audio) + strlen($chunk) > self::MAX_OPENING_AUDIO_BYTES) {
                        $oversized = true;
                        return 0;
                    }
                    $audio .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $info = $curl->get_info();
            $mpeg = str_starts_with($audio, 'ID3') ||
                (strlen($audio) >= 2 && ord($audio[0]) === 0xff && (ord($audio[1]) & 0xe0) === 0xe0);
            if ($result === false || $oversized || $curl->get_errno() || (int) ($info['http_code'] ?? 0) !== 200 ||
                    strlen($audio) < 128 ||
                    !preg_match('~\Aaudio/mpeg(?:\s*;|\s*\z)~i', $info['content_type'] ?? '') || !$mpeg) {
                throw new invalid_provider_instance_response('Azure opening audio synthesis failed');
            }
            return $audio;
        } catch (\Throwable $e) {
            // Never expose transport details, credentials, opening text, or response bodies.
            throw new invalid_provider_instance_response('Azure opening audio synthesis failed');
        }
    }

    public function open_live_conversation(string $offer, string $instructions, string $opening, float $speed): string
    {
        if (!self::valid_offer($offer) || !is_finite($speed)) {
            throw new invalid_provider_instance_configuration('Invalid live conversation request');
        }
        if ($opening !== '') {
            $instructions .= "\n\nFor your first response only, say this opening line verbatim, then wait for the learner:\n" . $opening;
        }
        $session = [
            'modalities' => ['text', 'audio'],
            'instructions' => $instructions,
            'voice' => ['type' => 'azure-standard', 'name' => $this->voice,
                'rate' => number_format(max(0.5, min(1.5, $speed)), 2, '.', '')],
            'input_audio_transcription' => $this->transcription,
            'turn_detection' => ['type' => 'server_vad', 'silence_duration_ms' => $this->silence, 'auto_truncate' => true],
        ];
        $url = rtrim($this->endpoint, '/') . '/voice-live/realtime/calls?' . http_build_query([
            'api-version' => self::API_VERSION, 'model' => $this->model,
        ], '', '&', PHP_QUERY_RFC3986);
        try {
            $curl = $this->base_factory->curl();
            $curl->setHeader(['api-key: ' . $this->key, 'Accept: application/sdp']);
            $answer = $curl->post($url, ['sdp' => $offer, 'session' => json_encode($session, JSON_THROW_ON_ERROR)], [
                'CURLOPT_FOLLOWLOCATION' => false,
                'CURLOPT_CONNECTTIMEOUT' => 5,
                'CURLOPT_TIMEOUT' => 15,
                'CURLOPT_SSL_VERIFYPEER' => true,
                'CURLOPT_SSL_VERIFYHOST' => 2,
            ]);
            $info = $curl->get_info();
            $errno = (int) $curl->get_errno();
            $status = (int) ($info['http_code'] ?? 0);
        } catch (\Throwable $e) {
            $this->log_signaling_failure('request_exception');
            throw new invalid_provider_instance_response('Azure Voice Live connection failed');
        }

        if ($errno !== 0 || $status !== 201 || !is_string($answer) || !self::valid_offer($answer)) {
            $reason = $errno !== 0 ? 'transport_error' : ($status !== 201 ? 'unexpected_status' : 'invalid_sdp_answer');
            $this->log_signaling_failure($reason, $status, $errno, $answer, (array) $curl->getResponse());
            throw new invalid_provider_instance_response('Azure Voice Live connection failed');
        }

        return $answer;
    }

    /**
     * Send only structured failure metadata to the server log, never the request or the raw response.
     */
    private function log_signaling_failure(
        string $reason,
        int $status = 0,
        int $errno = 0,
        #[\SensitiveParameter] mixed $response = null,
        #[\SensitiveParameter] array $headers = [],
    ): void {
        $message = sprintf(
            '[local_mxaimanager] Azure Voice Live signaling failed: model=%s reason=%s http_status=%d curl_errno=%d',
            $this->safe_diagnostic_token($this->model) ?? '[redacted]',
            $reason,
            $status,
            $errno,
        );
        if ($status >= 400 && $status <= 599 && is_string($response) && strlen($response) <= self::MAX_ERROR_JSON_BYTES) {
            $body = json_decode($response, true, 16);
            $code = $this->safe_diagnostic_token($body['error']['code'] ?? null);
            if ($code !== null) {
                $message .= ' azure_error_code=' . $code;
            }
        }

        $headers = array_change_key_case($headers);
        foreach (['apim-request-id', 'x-ms-request-id', 'x-request-id', 'request-id'] as $name) {
            $request_id = $this->safe_diagnostic_token($headers[$name] ?? null);
            if ($request_id !== null) {
                $message .= ' azure_request_id=' . $request_id;
                break;
            }
        }
        $this->write_signaling_diagnostic($message);
    }

    private function safe_diagnostic_token(#[\SensitiveParameter] mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[a-z0-9][a-z0-9._-]{0,79}\z/i', $value) === 1 &&
            !str_contains($value, $this->key) ? $value : null;
    }

    /** Keep diagnostics in the server log, not in Moodle's browser debugging output. */
    protected function write_signaling_diagnostic(string $message): void
    {
        error_log($message);
    }
}
