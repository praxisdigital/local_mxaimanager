<?php

namespace local_mxaimanager\app\ai\feature;


// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();

// @codeCoverageIgnoreEnd

use local_mxaimanager\app\ai\provider\message;
use local_mxaimanager\app\ai\provider\completion_capabilities;
use local_mxaimanager\app\ai\provider\completion_options;
use local_mxaimanager\app\ai\provider\completion_result;
use local_mxaimanager\app\ai\provider\completion_usage;
use local_mxaimanager\app\ai\provider\providers\interfaces\configurable_chat;
use local_mxaimanager\app\ai\provider\providers\interfaces\structured_response_normalizer;
use local_mxaimanager\app\ai\provider\tool_chat_turn;
use local_mxaimanager\app\ai\provider\tool_completion_request;
use local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion;
use local_mxaimanager\app\ai\provider\providers\interfaces\create_audio;
use local_mxaimanager\app\ai\provider\providers\interfaces\create_embedding;
use local_mxaimanager\app\ai\provider\providers\interfaces\create_image;
use local_mxaimanager\app\ai\provider\providers\interfaces\create_transcription;
use local_mxaimanager\app\ai\provider\transcription;
use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;
use local_mxaimanager\app\exceptions\invalid_provider_instance_response;
use local_mxaimanager\app\factory as base_factory;

class action_handler
{
    private base_factory $base_factory;

    /**
     * Maximum number of continuation attempts when a chat completion response
     * is truncated (finish_reason = 'length') during JSON mode requests.
     */
    public const MAX_CONTINUATION_ATTEMPTS = 10;

    public function __construct(base_factory $base_factory)
    {
        $this->base_factory = $base_factory;
    }

    /**
     * @param int $provider_id
     * @param array $config_json
     * @return chat_completion|create_embedding
     */
    protected function get_provider_handler_provider_and_settings_json(
        int $provider_id,
        array $config_json
    ): mixed {
        // Get the provider.
        $provider = $this->base_factory->ai()->provider()->repository()->get_by_id($provider_id);

        // Get the provider handler classname.
        $provider_handler_classname = $provider->get_classname();

        // Create the provider handler.
        return new $provider_handler_classname($this->base_factory, $config_json);
    }

    /**
     * @param entity $feature
     * @param message[] $messages
     * @param bool $json_mode Whether to enable JSON mode (forces the response to be valid JSON).
     * @param array|null $json_schema Optional JSON schema to enforce structured output (implies JSON mode).
     * @param int $provider_id
     * @param array $config_json
     * @return string
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     */
    public function chat_completion(
        entity $feature,
        array $messages,
        bool $json_mode,
        ?array $json_schema,
        int $provider_id,
        array $config_json
    ): string {
        return $this->chat_completion_detailed(
            $feature, $messages, $json_mode, $json_schema, $provider_id, $config_json,
            new completion_options(max_continuations: self::MAX_CONTINUATION_ATTEMPTS)
        )->text;
    }

    public function completion_capabilities(int $provider_id, array $config_json): completion_capabilities
    {
        return completion_capabilities::for_provider(
            $this->get_provider_handler_provider_and_settings_json($provider_id, $config_json)
        );
    }

    public function chat_completion_detailed(
        entity $feature,
        array $messages,
        bool $json_mode,
        ?array $json_schema,
        int $provider_id,
        array $config_json,
        completion_options $options
    ): completion_result {
        $handler = $this->get_provider_handler_provider_and_settings_json(
            $provider_id,
            $config_json
        );

        // Validate interface.
        if (!($handler instanceof chat_completion)) {
            throw new invalid_provider_instance_configuration(
                'Provider instance ID: ' . $provider_id . ' does not support chat completion'
            );
        }

        completion_capabilities::for_provider($handler)->validate($options, false);
        $provideroptions = $this->provider_options($options);
        if ($handler instanceof configurable_chat && $provideroptions != new completion_options()) {
            $handler = $handler->with_options($provideroptions);
        }
        $json = $json_mode || $json_schema !== null;
        $start = hrtime(true);
        $text = '';
        $usage = null;
        for ($count = 1; ; $count++) {
            $request = $this->observe_request(
                $options, $count > 1, $messages, $json_schema, [],
                fn() => $handler->chat_completion($messages, $json_mode, $json_schema)
            );
            $this->log_usage($feature, $request);
            $current = completion_usage::from_request($request);
            $usage = $usage === null ? $current : $usage->plus($current);
            $text .= $request->get_response();
            $finish = $request->get_finish_reason();
            if (!$json || $finish !== 'length' || $count > $options->max_continuations) {
                break;
            }
            $messages[] = new message('assistant', $request->get_response());
            $messages[] = new message('user',
                'Continue exactly from where you left off. Output ONLY the remaining part of the JSON. '
                . 'Do not repeat any previous content, do not add explanations, and do not start a new JSON object.'
            );
        }
        $text = $json ? $this->strip_markdown_json_wrapper($text) : $text;
        if ($json && $handler instanceof structured_response_normalizer) {
            $text = $handler->normalize_structured_response($text, $json_schema, $finish);
        }
        return new completion_result($text,
            $usage, $finish, (int) ((hrtime(true) - $start) / 1000000), $count);
    }

    /** Complete a single tool turn without the text-only continuation path. */
    public function complete_tools(
        entity $feature,
        array $messages,
        array $tools,
        ?string $binding,
        int $provider_id,
        array $config_json
    ): array {
        return get_object_vars($this->complete_tools_detailed(
            $feature, $messages, $tools, $binding, $provider_id, $config_json, new completion_options()
        )->turn);
    }

    public function complete_tools_detailed(
        entity $feature,
        array $messages,
        array $tools,
        ?string $binding,
        int $provider_id,
        array $config_json,
        completion_options $options
    ): completion_result {
        global $CFG;

        $handler = $this->get_provider_handler_provider_and_settings_json($provider_id, $config_json);
        $identity = json_encode([$provider_id, get_class($handler), $config_json], JSON_THROW_ON_ERROR);
        $current_binding = hash_hmac('sha256', $identity, $CFG->passwordsaltmain ?? '');
        if ($binding !== null && !hash_equals($current_binding, $binding)) {
            throw new invalid_provider_instance_configuration('Tool conversation provider binding has changed');
        }

        $adapter = \local_mxaimanager\app\ai\provider\tool_transport::for_provider(
            $handler, $this->base_factory, $config_json
        );
        if ($adapter === null) {
            throw new invalid_provider_instance_configuration('Native tool transport is unavailable for the configured provider');
        }
        completion_capabilities::for_provider($handler)->validate($options, true);
        $start = hrtime(true);
        $provideroptions = $this->provider_options($options);
        $request = $this->observe_request(
            $options, false, $messages, null, $tools, fn() => $adapter->complete_detailed($messages, $tools, $provideroptions)
        );
        $this->log_usage($feature, $request);
        if (tool_completion_request::has_failed_finish_reason($request->get_finish_reason())) {
            throw new invalid_provider_instance_response('Tool completion was truncated or failed');
        }
        $turn = new tool_chat_turn($request->get_response(), $request->get_calls(), $current_binding,
            $request->get_finish_reason(), $request->get_input_tokens(), $request->get_output_tokens());
        return new completion_result($turn->text, completion_usage::from_request($request), $turn->finish_reason,
            (int) ((hrtime(true) - $start) / 1000000), 1, $turn);
    }

    /** Keep caller-owned observers out of provider configuration and request payloads. */
    private function provider_options(completion_options $options): completion_options
    {
        return new completion_options(
            $options->max_continuations, $options->max_output_tokens, $options->timeout_seconds,
            $options->cache_key, $options->cache_retention, $options->parallel_tool_calls
        );
    }

    /**
     * Notify the caller around one provider request without affecting its outcome.
     *
     * @param \Closure $request Provider operation returning a chat completion request.
     */
    private function observe_request(completion_options $options, bool $continuation, array $messages,
            ?array $schema, array $tools, \Closure $request): mixed
    {
        if ($options->on_request === null) {
            return $request();
        }
        $finish = null;
        try {
            $bytes = null;
            try {
                $input = ['messages' => $messages];
                if ($schema !== null) {
                    $input['response_schema'] = $schema;
                }
                if ($tools) {
                    $input['tools'] = $tools;
                }
                $bytes = strlen(json_encode($this->canonical_input($input),
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
            } catch (\Throwable $ignored) {
                // Input size is unknown, not zero, when it cannot be encoded.
            }
            $finish = ($options->on_request)($continuation, $bytes);
        } catch (\Throwable $ignored) {
            // Observation is best-effort and must not affect the provider request.
        }
        $usage = null;
        try {
            $result = $request();
            if ($finish instanceof \Closure) {
                try {
                    $usage = completion_usage::from_request($result);
                } catch (\Throwable $ignored) {
                    // A missing usage value must not alter the request outcome.
                }
            }
            return $result;
        } finally {
            if ($finish instanceof \Closure) {
                try {
                    $finish($usage);
                } catch (\Throwable $ignored) {
                    // Observation must not mask a successful response or provider failure.
                }
            }
        }
    }

    /** Normalize logical input, not provider-specific wire payloads. */
    private function canonical_input(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 128) {
            throw new \UnexpectedValueException('Input exceeds nesting limit');
        }
        if ($value instanceof message) {
            $value = $value->jsonSerialize();
        } else if ($value instanceof \stdClass) {
            $value = (array)$value;
        } else if (is_object($value)) {
            throw new \UnexpectedValueException('Unsupported input object');
        }
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            foreach ($value as $key => $item) {
                $value[$key] = $this->canonical_input($item, $depth + 1);
            }
        }
        return $value;
    }

    /**
     * Log a chat completion request/response to the usage logs.
     *
     * @param entity $feature
     * @param \local_mxaimanager\app\ai\provider\chat_completion_request $chat_completion_request
     */
    private function log_usage(
        entity $feature,
        \local_mxaimanager\app\ai\provider\chat_completion_request $chat_completion_request
    ): void {
        (new usage_logger($this->base_factory))->insert([
            'feature_id' => $feature->get_id(),
            'input_tokens' => $chat_completion_request->get_input_tokens(),
            'output_tokens' => $chat_completion_request->get_output_tokens(),
            'user_id' => $this->base_factory->user()->id,
            'timecreated' => time(),
        ]);
    }

    /**
     * Strip markdown code block wrappers (```json ... ``` or ``` ... ```) from a response string.
     *
     * Some models wrap their JSON output in markdown code fences even when JSON mode is enabled.
     * This method removes those wrappers so the consumer receives pure JSON.
     *
     * @param string $response The raw response string.
     * @return string The response with markdown code block wrapper removed, if present.
     */
    private function strip_markdown_json_wrapper(string $response): string
    {
        $trimmed = trim($response);

        if (preg_match('/^```(?:json)?\s*\n(.*)\n```$/s', $trimmed, $matches)) {
            return trim($matches[1]);
        }

        return $response;
    }

    /**
     * @param entity $feature
     * @param string $input
     * @param int $dimension
     * @param int $provider_id
     * @param array $config_json
     * @return float[]
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     */
    public function create_embedding(
        entity $feature,
        string $input,
        int $dimension,
        int $provider_id,
        array $config_json
    ): array {
        // Get the provider handler.
        $handler = $this->get_provider_handler_provider_and_settings_json(
            $provider_id,
            $config_json
        );

        // Validate interface.
        if (!($handler instanceof create_embedding)) {
            throw new invalid_provider_instance_configuration(
                'Provider instance ID: ' . $provider_id . ' does not support embedding creation'
            );
        }

        // Make the chat request.
        $create_embedding_request = $handler->get_embedding($input, $dimension);

        // Log the request and response.
        (new usage_logger($this->base_factory))->insert([
            'feature_id' => $feature->get_id(),
            'input_tokens' => $create_embedding_request->get_input_tokens(),
            'output_tokens' => $create_embedding_request->get_output_tokens(),
            'user_id' => $this->base_factory->user()->id,
            'timecreated' => time(),
        ]);

        // Return the response.
        return $create_embedding_request->get_response();
    }

    /**
     * @param entity $feature
     * @param string $prompt
     * @param bool $return_b64 Whether to return the image as a base64 string. Default is false. If false, returns a URL to the image instead.
     * @param int $provider_id
     * @param array $config_json
     * @return string
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     */
    public function create_image(
        entity $feature,
        string $prompt,
        bool $return_b64,
        int $provider_id,
        array $config_json
    ): string {
        // Get the provider handler.
        $handler = $this->get_provider_handler_provider_and_settings_json(
            $provider_id,
            $config_json
        );

        // Validate interface.
        if (!($handler instanceof create_image)) {
            throw new invalid_provider_instance_configuration(
                'Provider instance ID: ' . $provider_id . ' does not support image creation'
            );
        }

        // Make the image creation request.
        $create_image_request = $handler->create_image($prompt, $return_b64);

        // Log the request and response.
        (new usage_logger($this->base_factory))->insert([
            'feature_id' => $feature->get_id(),
            'input_tokens' => $create_image_request->get_input_tokens(),
            'output_tokens' => $create_image_request->get_output_tokens(),
            'user_id' => $this->base_factory->user()->id,
            'timecreated' => time(),
        ]);

        return $create_image_request->get_response();
    }

    /**
     * @param entity $feature
     * @param string $audio_filepath
     * @param int $provider_id
     * @param array $config_json
     * @return transcription
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     */
    public function create_transcription(
        entity $feature,
        string $audio_filepath,
        int $provider_id,
        array $config_json
    ): transcription {
        // Get the provider handler.
        $handler = $this->get_provider_handler_provider_and_settings_json(
            $provider_id,
            $config_json
        );

        // Validate interface.
        if (!($handler instanceof create_transcription)) {
            throw new invalid_provider_instance_configuration(
                'Provider instance ID: ' . $provider_id . ' does not support transcription creation'
            );
        }

        // Make the transcription request.
        $create_transcription_request = $handler->create_transcription($audio_filepath);

        // Log the request and response.
        (new usage_logger($this->base_factory))->insert([
            'feature_id' => $feature->get_id(),
            'input_tokens' => $create_transcription_request->get_input_tokens(),
            'output_tokens' => $create_transcription_request->get_output_tokens(),
            'user_id' => $this->base_factory->user()->id,
            'timecreated' => time(),
        ]);

        return $create_transcription_request->get_response();
    }

    /**
     * @param entity $feature
     * @param string $text The text to synthesize.
     * @param int $provider_id
     * @param array $config_json
     * @return string Base64-encoded audio.
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     */
    public function create_audio(
        entity $feature,
        string $text,
        int $provider_id,
        array $config_json
    ): string {
        // Get the provider handler.
        $handler = $this->get_provider_handler_provider_and_settings_json(
            $provider_id,
            $config_json
        );

        // Validate interface.
        if (!($handler instanceof create_audio)) {
            throw new invalid_provider_instance_configuration(
                'Provider instance ID: ' . $provider_id . ' does not support audio creation'
            );
        }

        // Make the audio creation request.
        $create_audio_request = $handler->create_audio($text);

        // Log the request and response.
        (new usage_logger($this->base_factory))->insert([
            'feature_id' => $feature->get_id(),
            'input_tokens' => $create_audio_request->get_input_tokens(),
            'output_tokens' => $create_audio_request->get_output_tokens(),
            'user_id' => $this->base_factory->user()->id,
            'timecreated' => time(),
        ]);

        return $create_audio_request->get_response();
    }
}
