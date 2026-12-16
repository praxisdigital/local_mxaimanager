<?php

namespace local_mxaimanager\app\ai\provider\providers;


// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();

// @codeCoverageIgnoreEnd

use local_mxaimanager\app\ai\provider\chat_completion_request;
use local_mxaimanager\app\ai\provider\create_audio_request;
use local_mxaimanager\app\ai\provider\create_embedding_request;
use local_mxaimanager\app\ai\provider\create_transcription_request;
use local_mxaimanager\app\ai\provider\image_generation_request;
use local_mxaimanager\app\ai\provider\transcription;
use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;
use local_mxaimanager\app\exceptions\invalid_provider_instance_response;
use local_mxaimanager\app\exceptions\provider_failure;
use local_mxaimanager\app\factory as base_factory;

class openai extends provider implements interfaces\chat_completion, interfaces\create_embedding,
                                         interfaces\create_image, interfaces\create_transcription,
                                         interfaces\create_audio, interfaces\configurable_chat,
                                         interfaces\structured_response_normalizer
{
    use chat_options;
    private const TTS_ALLOWED_VOICES = ['alloy', 'echo', 'fable', 'onyx', 'nova', 'shimmer'];
    private const TTS_ALLOWED_FORMATS = ['mp3', 'opus', 'aac', 'flac', 'wav', 'pcm'];
    private const TTS_DEFAULT_VOICE = 'alloy';
    private const TTS_DEFAULT_FORMAT = 'mp3';

    private \curl $curl;
    private string $base_url;
    private string $api_key;
    private string $chat_model;
    private string $embedding_model;
    private string $image_model;
    private string $transcription_model;
    private string $tts_model;
    private string $tts_voice;
    private string $tts_format;

    /**
     * @throws invalid_provider_instance_configuration
     */
    public function __construct(base_factory $base_factory, array $json_config)
    {
        $this->base_factory = $base_factory;
        $this->base_url = $json_config['base_url'] ?? '';
        $this->api_key = $json_config['api_key'] ?? '';
        $this->chat_model = $json_config['chat_model'] ?? '';
        $this->embedding_model = $json_config['embedding_model'] ?? '';
        $this->image_model = $json_config['image_model'] ?? '';
        $this->transcription_model = $json_config['transcription_model'] ?? '';
        $this->tts_model = $json_config['tts_model'] ?? '';
        $this->tts_voice = $json_config['tts_voice'] ?? '';
        $this->tts_format = $json_config['tts_format'] ?? '';

        if (empty($this->base_url) || empty($this->api_key)) {
            throw new invalid_provider_instance_configuration('OpenAI is missing base url and/or api key');
        }

        $this->curl = $this->base_factory->curl();
        $this->curl->setHeader([
            "Authorization: Bearer {$this->api_key}",
            'Content-Type: application/json'
        ]);
    }

    private static function add_chat_model_field(\MoodleQuickForm $mform, string $element_name_prefix): void
    {
        $mform->addElement(
            'text',
            "{$element_name_prefix}chat_model",
            get_string('default_chat_model', 'local_mxaimanager'),
            [
                'action' => interfaces\chat_completion::class
            ]
        );
        $mform->setType("{$element_name_prefix}chat_model", PARAM_TEXT);
        $mform->addHelpButton("{$element_name_prefix}chat_model", 'openai_chat_model', 'local_mxaimanager');
    }

    private static function add_embedding_model_field(\MoodleQuickForm $mform, string $element_name_prefix): void
    {
        $mform->addElement(
            'text',
            "{$element_name_prefix}embedding_model",
            get_string('default_embedding_model', 'local_mxaimanager'),
            [
                'action' => interfaces\create_embedding::class
            ]
        );
        $mform->setType("{$element_name_prefix}embedding_model", PARAM_TEXT);
        $mform->addHelpButton("{$element_name_prefix}embedding_model", 'openai_embedding_model', 'local_mxaimanager');
    }

    private static function add_image_model_field(\MoodleQuickForm $mform, string $element_name_prefix): void
    {
        $mform->addElement(
            'text',
            "{$element_name_prefix}image_model",
            get_string('default_image_model', 'local_mxaimanager'),
            [
                'action' => interfaces\create_image::class
            ]
        );
        $mform->setType("{$element_name_prefix}image_model", PARAM_TEXT);
        $mform->addHelpButton("{$element_name_prefix}image_model", 'openai_image_model', 'local_mxaimanager');
    }

    private static function add_transcription_model_field(\MoodleQuickForm $mform, string $element_name_prefix): void
    {
        $mform->addElement(
            'text',
            "{$element_name_prefix}transcription_model",
            get_string('default_transcription_model', 'local_mxaimanager'),
            [
                'action' => interfaces\create_transcription::class
            ]
        );
        $mform->setType("{$element_name_prefix}transcription_model", PARAM_TEXT);
        $mform->addHelpButton(
            "{$element_name_prefix}transcription_model",
            'openai_transcription_model',
            'local_mxaimanager'
        );
    }

    private static function add_tts_model_field(\MoodleQuickForm $mform, string $element_name_prefix): void
    {
        $mform->addElement(
            'text',
            "{$element_name_prefix}tts_model",
            get_string('default_tts_model', 'local_mxaimanager'),
            [
                'action' => interfaces\create_audio::class
            ]
        );
        $mform->setType("{$element_name_prefix}tts_model", PARAM_TEXT);
        $mform->addHelpButton("{$element_name_prefix}tts_model", 'openai_tts_model', 'local_mxaimanager');
    }

    private static function add_tts_voice_field(\MoodleQuickForm $mform, string $element_name_prefix): void
    {
        $voice_options = array_combine(self::TTS_ALLOWED_VOICES, self::TTS_ALLOWED_VOICES);
        $mform->addElement(
            'select',
            "{$element_name_prefix}tts_voice",
            get_string('default_tts_voice', 'local_mxaimanager'),
            $voice_options,
            [
                'action' => interfaces\create_audio::class
            ]
        );
        $mform->setDefault("{$element_name_prefix}tts_voice", self::TTS_DEFAULT_VOICE);
        $mform->addHelpButton("{$element_name_prefix}tts_voice", 'openai_tts_voice', 'local_mxaimanager');
    }

    private static function add_tts_format_field(\MoodleQuickForm $mform, string $element_name_prefix): void
    {
        $format_options = array_combine(self::TTS_ALLOWED_FORMATS, self::TTS_ALLOWED_FORMATS);
        $mform->addElement(
            'select',
            "{$element_name_prefix}tts_format",
            get_string('default_tts_format', 'local_mxaimanager'),
            $format_options,
            [
                'action' => interfaces\create_audio::class
            ]
        );
        $mform->setDefault("{$element_name_prefix}tts_format", self::TTS_DEFAULT_FORMAT);
        $mform->addHelpButton("{$element_name_prefix}tts_format", 'openai_tts_format', 'local_mxaimanager');
    }

    public static function moodleform_definition(\MoodleQuickForm $mform, string $element_name_prefix): void
    {
        // Add base_url field
        $mform->addElement('text', "{$element_name_prefix}base_url", get_string('base_url', 'local_mxaimanager'));
        $mform->setType("{$element_name_prefix}base_url", PARAM_URL);
        $mform->setDefault("{$element_name_prefix}base_url", 'https://api.openai.com');

        // Add api_key field
        $mform->addElement('text', "{$element_name_prefix}api_key", get_string('api_key', 'local_mxaimanager'));
        $mform->setType("{$element_name_prefix}api_key", PARAM_TEXT);
        $mform->setDefault("{$element_name_prefix}api_key", '');

        // Add chat model field
        self::add_chat_model_field($mform, $element_name_prefix);

        // Add embedding model field
        self::add_embedding_model_field($mform, $element_name_prefix);

        // Add image model field
        self::add_image_model_field($mform, $element_name_prefix);

        // Add transcription model field
        self::add_transcription_model_field($mform, $element_name_prefix);

        // Add TTS fields.
        self::add_tts_model_field($mform, $element_name_prefix);
        self::add_tts_voice_field($mform, $element_name_prefix);
        self::add_tts_format_field($mform, $element_name_prefix);
    }

    public static function moodleform_validation(array $data, string $element_name_prefix): array
    {
        $errors = [];

        if (empty($data["{$element_name_prefix}base_url"])) {
            $errors["{$element_name_prefix}base_url"] = get_string('required');
        }

        if (empty($data["{$element_name_prefix}api_key"])) {
            $errors["{$element_name_prefix}api_key"] = get_string('required');
        }

        if (empty($data["{$element_name_prefix}chat_model"])) {
            $errors["{$element_name_prefix}chat_model"] = get_string('required');
        }

        if (empty($data["{$element_name_prefix}embedding_model"])) {
            $errors["{$element_name_prefix}embedding_model"] = get_string('required');
        }

        if (empty($data["{$element_name_prefix}image_model"])) {
            $errors["{$element_name_prefix}image_model"] = get_string('required');
        }

        if (empty($data["{$element_name_prefix}transcription_model"])) {
            $errors["{$element_name_prefix}transcription_model"] = get_string('required');
        }

        if (empty($data["{$element_name_prefix}tts_model"])) {
            $errors["{$element_name_prefix}tts_model"] = get_string('required');
        }

        return $errors;
    }

    public static function action_moodleform_definition(
        \MoodleQuickForm $mform,
        string $interface,
        string $element_name_prefix
    ): void {
        switch ($interface) {
            case interfaces\chat_completion::class:
                self::add_chat_model_field($mform, $element_name_prefix);
                break;
            case interfaces\create_embedding::class:
                self::add_embedding_model_field($mform, $element_name_prefix);
                break;
            case interfaces\create_image::class:
                self::add_image_model_field($mform, $element_name_prefix);
                break;
            case interfaces\create_transcription::class:
                self::add_transcription_model_field($mform, $element_name_prefix);
                break;
            case interfaces\create_audio::class:
                self::add_tts_model_field($mform, $element_name_prefix);
                self::add_tts_voice_field($mform, $element_name_prefix);
                self::add_tts_format_field($mform, $element_name_prefix);
                break;
            default:
        }
    }

    /**
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     */
    public function chat_completion(
        array $messages,
        bool $json_mode = false,
        ?array $json_schema = null
    ): chat_completion_request {
        if (empty($this->chat_model)) {
            throw new invalid_provider_instance_configuration('Chat model is not configured');
        }

        $messages = $this->merge_system_messages($messages);

        $payload = [
            'model' => $this->chat_model,
            'messages' => $messages,
        ];
        if ($this->completion_options?->max_output_tokens !== null) {
            $payload['max_completion_tokens'] = $this->completion_options->max_output_tokens;
        }
        if ($this->completion_options?->cache_key !== null) {
            $payload['prompt_cache_key'] = $this->completion_options->cache_key;
        }
        if ($this->completion_options?->cache_retention !== null) {
            $payload['prompt_cache_retention'] = $this->completion_options->cache_retention;
        }

        if ($json_schema !== null) {
            $wire_schema = self::requires_schema_envelope($json_schema)
                ? ['type' => 'object', 'properties' => (object)['result' => $json_schema],
                    'required' => ['result'], 'additionalProperties' => false]
                : $json_schema;
            $payload['response_format'] = [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'response_schema',
                    'schema' => $wire_schema
                ],
            ];
        } elseif ($json_mode) {
            $payload['response_format'] = [
                'type' => 'json_object',
            ];
        }

        try {
            $response = $this->post_chat(
                "{$this->base_url}/v1/chat/completions",
                json_encode($payload, JSON_THROW_ON_ERROR)
            );

            $json = json_decode($response, true, 512, JSON_THROW_ON_ERROR);

            if (self::requires_schema_envelope($json_schema) &&
                    !empty($json['choices'][0]['message']['refusal'])) {
                throw new \Exception('OpenAI refused the structured response.');
            }
            if (!isset($json['choices'][0]['message']['content'])) {
                throw new \Exception('Missing content in OpenAI response.');
            }

            return new chat_completion_request(
                $payload,
                $json,
                $json['choices'][0]['message']['content'],
                $json['usage']['prompt_tokens'] ?? 0,
                $json['usage']['completion_tokens'] ?? 0,
                $json['choices'][0]['finish_reason'] ?? 'stop'
            );
        } catch (provider_failure $t) {
            throw $t;
        } catch (\Throwable $t) {
            throw new invalid_provider_instance_response('Invalid response from OpenAI.');
        }
    }

    /** OpenAI disallows composition keywords at the root of a response schema. */
    public static function requires_schema_envelope(?array $schema): bool
    {
        return $schema !== null && array_key_exists('anyOf', $schema);
    }

    public function normalize_structured_response(string $text, ?array $schema, ?string $finishreason): string
    {
        if (!self::requires_schema_envelope($schema)) {
            return $text;
        }
        if ($finishreason !== 'stop') {
            throw new invalid_provider_instance_response('Incomplete structured response envelope');
        }
        try {
            return self::unwrap_schema_response($text);
        } catch (invalid_provider_instance_response $e) {
            throw new provider_failure('invalid_structured_response', true);
        }
    }

    /** Decode only the complete wire response; never expose a malformed envelope as caller data. */
    public static function unwrap_schema_response(string $text): string
    {
        try {
            $envelope = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
            if (!$envelope instanceof \stdClass || count(get_object_vars($envelope)) !== 1 ||
                    !property_exists($envelope, 'result')) {
                throw new \UnexpectedValueException('Invalid response envelope');
            }
            return json_encode($envelope->result, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new invalid_provider_instance_response('Invalid structured response envelope', previous: $e);
        }
    }

    /**
     * @throws invalid_provider_instance_response
     * @throws invalid_provider_instance_configuration
     */
    public function get_embedding(string $input, ?int $dimension): create_embedding_request
    {
        if (empty($this->embedding_model)) {
            throw new invalid_provider_instance_configuration('Embedding model is not configured');
        }

        $payload = [
            'model' => $this->embedding_model,
            'input' => $input,
            'dimensions' => $dimension
        ];

        try {
            $response = $this->curl->post(
                "{$this->base_url}/v1/embeddings",
                json_encode($payload, JSON_THROW_ON_ERROR)
            );

            $json = json_decode($response, true, 512, JSON_THROW_ON_ERROR);

            if (!isset($json['data'][0]['embedding'])) {
                throw new \Exception('Missing embedding data in OpenAI response.');
            }

            return new create_embedding_request(
                $payload,
                $json,
                $json['data'][0]['embedding'],
                $json['usage']['prompt_tokens'],
                $json['usage']['total_tokens']
            );
        } catch (\Throwable $t) {
            throw new invalid_provider_instance_response('Invalid response from OpenAI.');
        }
    }

    /**
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     */
    public function create_image(
        string $prompt,
        bool $return_b64 = false
    ): image_generation_request {
        if (empty($this->image_model)) {
            throw new invalid_provider_instance_configuration('Image model is not configured');
        }

        $payload = [
            'model' => $this->image_model,
            'prompt' => $prompt,
        ];
        if (!$return_b64) {
            throw new \Exception('Openai new API only accepts b64_json');
        }
        try {
            $response = $this->curl->post(
                "{$this->base_url}/v1/images/generations",
                json_encode($payload, JSON_THROW_ON_ERROR)
            );
        } catch (\Throwable $t) {
            throw new provider_failure('connection', false);
        }

        try {
            provider_failure::check($this->curl, $response);
        } catch (provider_failure $failure) {
            // Generation may already have incurred a charge. Never suggest automatic replay.
            $category = $failure->http_status === 404 ? 'model_unavailable' : $failure->category;
            throw new provider_failure($category, false, null, $failure->http_status);
        }
        if ($this->curl->get_errno()) {
            throw new provider_failure('connection', false);
        }
        $status = (int) ($this->curl->get_info()['http_code'] ?? 0);
        $json = is_string($response) ? json_decode($response, true) : null;
        if (in_array($status, [400, 422], true) || isset($json['error'])) {
            $code = $json['error']['code'] ?? null;
            $category = match ($code) {
                'moderation_blocked', 'content_policy_violation' => 'moderation',
                'model_not_found' => 'model_unavailable',
                default => 'request_rejected',
            };
            throw new provider_failure($category, false, null, $status ?: null);
        }
        $image = $json['data'][0]['b64_json'] ?? null;
        if (!is_string($image) || $image === '') {
            throw new provider_failure('invalid_image', false, null, $status ?: null);
        }

        return new image_generation_request($payload, $json, $image, 0, 0);
    }

    /**
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     */
    public function create_transcription(string $audio_filepath): create_transcription_request
    {
        if (empty($this->transcription_model)) {
            throw new invalid_provider_instance_configuration('Transcription model is not configured');
        }

        $fileData = [
            'file' => new \CURLFile($audio_filepath, mime_content_type($audio_filepath), basename($audio_filepath)),
            'model' => $this->transcription_model,
            'response_format' => 'verbose_json',
            'timestamp_granularities[]' => 'segment'
        ];

        // Temporarily remove content type headers for multipart upload
        $this->curl->resetHeader();
        $this->curl->setHeader([
            "Authorization: Bearer {$this->api_key}"
        ]);

        try {
            $response = $this->curl->post(
                "{$this->base_url}/v1/audio/transcriptions",
                $fileData
            );

            $json = json_decode($response, true, 512, JSON_THROW_ON_ERROR);

            if (!isset($json['text'])) {
                throw new \Exception('Missing text in OpenAI transcription response.');
            }

            $transcription = new transcription(
                $json['text'],
                $json['segments'] ?? []
            );

            return new create_transcription_request(
                $fileData,
                $json,
                $transcription,
                $json['usage']['prompt_tokens'] ?? 0,
                $json['usage']['completion_tokens'] ?? 0
            );
        } catch (\Throwable $t) {
            throw new invalid_provider_instance_response('Invalid response from OpenAI.');
        } finally {
            // Reset headers back to JSON
            $this->curl->resetHeader();
            $this->curl->setHeader([
                "Authorization: Bearer {$this->api_key}",
                'Content-Type: application/json'
            ]);
        }
    }

    /**
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     */
    public function create_audio(string $text): create_audio_request
    {
        if (empty($this->tts_model)) {
            throw new invalid_provider_instance_configuration('TTS model is not configured');
        }

        $voice = $this->tts_voice !== '' ? $this->tts_voice : self::TTS_DEFAULT_VOICE;
        if (!in_array($voice, self::TTS_ALLOWED_VOICES, true)) {
            throw new invalid_provider_instance_configuration(
                'TTS voice is not supported by OpenAI. Allowed: '
                    . implode(', ', self::TTS_ALLOWED_VOICES)
            );
        }

        $format = $this->tts_format !== '' ? $this->tts_format : self::TTS_DEFAULT_FORMAT;
        if (!in_array($format, self::TTS_ALLOWED_FORMATS, true)) {
            throw new invalid_provider_instance_configuration(
                'TTS format is not supported by OpenAI. Allowed: '
                    . implode(', ', self::TTS_ALLOWED_FORMATS)
            );
        }

        $payload = [
            'model' => $this->tts_model,
            'input' => $text,
            'voice' => $voice,
            'response_format' => $format,
        ];

        try {
            $response = $this->curl->post(
                "{$this->base_url}/v1/audio/speech",
                json_encode($payload, JSON_THROW_ON_ERROR)
            );

            // OpenAI TTS returns the raw audio bytes (not JSON). If the body parses as JSON
            // with an "error" key, the API rejected the request — surface that.
            $decoded = json_decode($response, true);
            if (is_array($decoded) && isset($decoded['error'])) {
                throw new \Exception('OpenAI TTS request failed.');
            }

            if ($response === '' || $response === false) {
                throw new \Exception('Empty audio response from OpenAI TTS');
            }

            return new create_audio_request(
                $payload,
                [],
                base64_encode($response),
                0,
                0
            );
        } catch (\Throwable $t) {
            throw new invalid_provider_instance_response('Invalid response from OpenAI.');
        }
    }
}
