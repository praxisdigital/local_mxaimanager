<?php

namespace local_mxaimanager\app\ai\provider\providers;


// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();

// @codeCoverageIgnoreEnd

use local_mxaimanager\app\ai\provider\chat_completion_request;
use local_mxaimanager\app\ai\provider\create_embedding_request;
use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;
use local_mxaimanager\app\exceptions\invalid_provider_instance_response;
use local_mxaimanager\app\factory as base_factory;

class nebius extends provider implements interfaces\chat_completion, interfaces\create_embedding
{
    private const DEFAULT_MAX_TOKENS = 32000;

    private \curl $curl;
    private string $base_url;
    private string $api_key;
    private string $chat_model;
    private string $embedding_model;
    private int $max_tokens;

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

        if (empty($this->base_url) || empty($this->api_key)) {
            throw new invalid_provider_instance_configuration('Nebius is missing base url and/or api key');
        }

        $max_tokens = $json_config['max_tokens'] ?? self::DEFAULT_MAX_TOKENS;
        if ($max_tokens === '') {
            $max_tokens = self::DEFAULT_MAX_TOKENS;
        }
        if (!self::is_valid_max_tokens($max_tokens)) {
            throw new invalid_provider_instance_configuration(get_string('nebius_max_tokens_invalid', 'local_mxaimanager'));
        }
        $this->max_tokens = (int) $max_tokens;

        $this->curl = $this->base_factory->curl();
        // A provider that stops answering must not hold a request open forever.
        $this->curl->setopt(['CURLOPT_CONNECTTIMEOUT' => 15, 'CURLOPT_TIMEOUT' => 180]);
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
        $mform->addHelpButton("{$element_name_prefix}chat_model", 'nebius_chat_model', 'local_mxaimanager');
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
        $mform->addHelpButton("{$element_name_prefix}embedding_model", 'nebius_embedding_model', 'local_mxaimanager');
    }

    private static function is_valid_max_tokens(mixed $value): bool
    {
        return (is_int($value) || is_string($value))
            && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false;
    }

    private static function add_max_tokens_field(\MoodleQuickForm $mform, string $element_name_prefix): void
    {
        $name = "{$element_name_prefix}max_tokens";
        $mform->addElement('text', $name, get_string('nebius_max_tokens', 'local_mxaimanager'));
        // Validate the original value instead of silently truncating decimals with PARAM_INT.
        $mform->setType($name, PARAM_RAW_TRIMMED);
        $mform->addHelpButton($name, 'nebius_max_tokens', 'local_mxaimanager');
    }

    public static function moodleform_definition(\MoodleQuickForm $mform, string $element_name_prefix): void
    {
        // Add base_url field
        $mform->addElement('text', "{$element_name_prefix}base_url", get_string('base_url', 'local_mxaimanager'));
        $mform->setType("{$element_name_prefix}base_url", PARAM_URL);
        $mform->setDefault("{$element_name_prefix}base_url", 'https://api.tokenfactory.nebius.com');

        // Add api_key field
        $mform->addElement('text', "{$element_name_prefix}api_key", get_string('api_key', 'local_mxaimanager'));
        $mform->setType("{$element_name_prefix}api_key", PARAM_TEXT);
        $mform->setDefault("{$element_name_prefix}api_key", '');

        // Add chat model field
        self::add_chat_model_field($mform, $element_name_prefix);
        self::add_max_tokens_field($mform, $element_name_prefix);

        // Add embedding model field
        self::add_embedding_model_field($mform, $element_name_prefix);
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

        $max_tokens = $data["{$element_name_prefix}max_tokens"] ?? self::DEFAULT_MAX_TOKENS;
        if ($max_tokens !== '' && !self::is_valid_max_tokens($max_tokens)) {
            $errors["{$element_name_prefix}max_tokens"] = get_string('nebius_max_tokens_invalid', 'local_mxaimanager');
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
            'max_tokens' => $this->max_tokens,
        ];

        if ($json_schema !== null) {
            $payload['response_format'] = [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'response_schema',
                    'schema' => $json_schema
                ],
            ];
        } elseif ($json_mode) {
            $payload['response_format'] = [
                'type' => 'json_object',
            ];
        }

        try {

            $response = $this->curl->post(
                "{$this->base_url}/v1/chat/completions",
                json_encode($payload, JSON_THROW_ON_ERROR)
            );

            try {
                $json = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable $t) {
                throw new \Exception(
                    'Failed to decode Nebius response as JSON. Nebius response: ' . $response,
                    previous: $t
                );
            }

            if (!isset($json['choices'][0]['message']['content'])) {
                throw new \Exception('Missing content in Nebius response. Nebius response: ' . $response);
            }

            return new chat_completion_request(
                $payload,
                $json,
                $json['choices'][0]['message']['content'],
                $json['usage']['prompt_tokens'],
                $json['usage']['completion_tokens'],
                $json['choices'][0]['finish_reason'] ?? 'stop'
            );
        } catch (\Throwable $t) {
            throw new invalid_provider_instance_response(
                'Invalid response from Nebius: ' . $t->getMessage(),
                previous: $t
            );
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
                throw new \Exception('Missing embedding data in Nebius response. Nebius response: ' . $response);
            }

            return new create_embedding_request(
                $payload,
                $json,
                $json['data'][0]['embedding'],
                $json['usage']['prompt_tokens'],
                $json['usage']['total_tokens']
            );
        } catch (\Throwable $t) {
            throw new invalid_provider_instance_response(
                'Invalid response from Nebius: ' . $t->getMessage(),
                previous: $t
            );
        }
    }
}
