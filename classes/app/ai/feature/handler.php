<?php

namespace local_mxaimanager\app\ai\feature;


// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();

// @codeCoverageIgnoreEnd

use local_mxaimanager\app\ai\provider\message;
use local_mxaimanager\app\ai\provider\completion_capabilities;
use local_mxaimanager\app\ai\provider\completion_options;
use local_mxaimanager\app\ai\provider\completion_result;
use local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion;
use local_mxaimanager\app\ai\provider\create_transcription_request;
use local_mxaimanager\app\ai\provider\transcription;
use local_mxaimanager\app\ai\provider\tool_chat_request;
use local_mxaimanager\app\ai\provider\tool_chat_turn;
use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;
use local_mxaimanager\app\exceptions\invalid_provider_instance_response;
use local_mxaimanager\app\exceptions\no_provider_instance_configured;
use local_mxaimanager\app\factory as base_factory;

class handler
{
    private base_factory $base_factory;
    private provider_resolver $provider_resolver;
    private action_handler $action_handler;
    private entity $feature;

    public function __construct(base_factory $base_factory, entity $feature)
    {
        $this->base_factory = $base_factory;
        $this->feature = $feature;
        $this->provider_resolver = $this->base_factory->ai()->feature()->provider_resolver(
            $base_factory,
            $this->feature
        );
        $this->action_handler = $this->base_factory->ai()->feature()->action_handler($base_factory);
    }

    /**
     * @param message[] $messages
     * @param bool $json_mode Whether to enable JSON mode (forces the response to be valid JSON).
     * @param array|null $json_schema Optional JSON schema to enforce structured output (implies JSON mode).
     * @return string
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     * @throws no_provider_instance_configured
     */
    public function chat_completion(array $messages, bool $json_mode = false, ?array $json_schema = null): string
    {
        // Get provider_id and settings_json for the action.
        [$provider_id, $config_json] = $this->provider_resolver->get_provider_and_config(
            \local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion::class
        );

        return $this->action_handler->chat_completion(
            $this->feature,
            $messages,
            $json_mode,
            $json_schema,
            $provider_id,
            $config_json
        );
    }

    public function completion_capabilities(): completion_capabilities
    {
        return $this->action_handler->completion_capabilities(
            ...$this->provider_resolver->get_provider_and_config(chat_completion::class)
        );
    }

    /**
     * Return only the configured chat provider and model, never its credentials or other settings.
     * Unknown providers are not assumed to use the built-in chat_model configuration.
     *
     * @return array{provider: string, model: string}|null
     */
    public function chat_identity(): ?array
    {
        try {
            [$id, $config] = $this->provider_resolver->get_provider_and_config(chat_completion::class);
            $class = $this->base_factory->ai()->provider()->repository()->get_by_id($id)->get_classname();
            $supported = [
                \local_mxaimanager\app\ai\provider\providers\openai::class => 'openai',
                \local_mxaimanager\app\ai\provider\providers\ollama::class => 'ollama',
                \local_mxaimanager\app\ai\provider\providers\mistral::class => 'mistral',
                \local_mxaimanager\app\ai\provider\providers\nebius::class => 'nebius',
            ];
            $model = $config['chat_model'] ?? null;
            if (!isset($supported[$class]) || !is_string($model) ||
                    !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/-]{0,127}\z/D', $model)) {
                return null;
            }
            return ['provider' => $supported[$class], 'model' => $model];
        } catch (\Throwable $error) {
            return null;
        }
    }

    public function chat_completion_detailed(
        array $messages,
        bool $json_mode = false,
        ?array $json_schema = null,
        ?completion_options $options = null
    ): completion_result {
        [$id, $config] = $this->provider_resolver->get_provider_and_config(chat_completion::class);
        return $this->action_handler->chat_completion_detailed(
            $this->feature, $messages, $json_mode, $json_schema, $id, $config, $options ?? new completion_options()
        );
    }

    public function complete_detailed(tool_chat_request $request, ?completion_options $options = null): completion_result
    {
        [$id, $config] = $this->provider_resolver->get_provider_and_config(chat_completion::class);
        return $this->action_handler->complete_tools_detailed(
            $this->feature, $request->messages, $request->tools, $request->binding, $id, $config,
            $options ?? new completion_options()
        );
    }

    /**
     * Complete one tool-capable chat turn using the feature's configured chat provider.
     *
     * Tool definitions use {name, description, parameters}. Assistant tool_calls and
     * returned calls use {id, name, arguments}; tool messages include tool_call_id and name.
     * The binding must be supplied on subsequent turns of the same tool conversation.
     *
     * @return tool_chat_turn
     */
    public function complete(tool_chat_request $request): tool_chat_turn
    {
        [$provider_id, $config_json] = $this->provider_resolver->get_provider_and_config(
            \local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion::class
        );

        $result = $this->action_handler->complete_tools(
            $this->feature, $request->messages, $request->tools, $request->binding, $provider_id, $config_json
        );
        return new tool_chat_turn(...$result);
    }

    /**
     * @param string $input
     * @param int $dimension
     * @return float[]
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     * @throws no_provider_instance_configured
     */
    public function create_embedding(string $input, int $dimension): array
    {
        // Get provider_id and settings_json for the action.
        [$provider_id, $config_json] = $this->provider_resolver->get_provider_and_config(
            \local_mxaimanager\app\ai\provider\providers\interfaces\create_embedding::class
        );

        return $this->action_handler->create_embedding($this->feature, $input, $dimension, $provider_id, $config_json);
    }

    /**
     * @param string $prompt
     * @param bool $return_b64
     * @return string
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     * @throws no_provider_instance_configured
     */
    public function create_image(string $prompt, bool $return_b64 = false): string
    {
        // Get provider_id and settings_json for the action.
        [$provider_id, $config_json] = $this->provider_resolver->get_provider_and_config(
            \local_mxaimanager\app\ai\provider\providers\interfaces\create_image::class
        );

        return $this->action_handler->create_image(
            $this->feature,
            $prompt,
            $return_b64,
            $provider_id,
            $config_json
        );
    }

    /**
     * @param string $audio_filepath
     * @return transcription
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     * @throws no_provider_instance_configured
     */
    public function create_transcription(string $audio_filepath): transcription
    {
        // Get provider_id and settings_json for the action.
        [$provider_id, $config_json] = $this->provider_resolver->get_provider_and_config(
            \local_mxaimanager\app\ai\provider\providers\interfaces\create_transcription::class
        );

        return $this->action_handler->create_transcription(
            $this->feature,
            $audio_filepath,
            $provider_id,
            $config_json
        );
    }

    /**
     * Synthesize audio (text-to-speech) from a text input.
     *
     * Returns the base64-encoded audio binary. Mimetype/format is determined by the
     * provider config (`tts_format`).
     *
     * @param string $text
     * @return string Base64-encoded audio.
     * @throws invalid_provider_instance_configuration
     * @throws invalid_provider_instance_response
     * @throws no_provider_instance_configured
     */
    public function create_audio(string $text): string
    {
        // Get provider_id and settings_json for the action.
        [$provider_id, $config_json] = $this->provider_resolver->get_provider_and_config(
            \local_mxaimanager\app\ai\provider\providers\interfaces\create_audio::class
        );

        return $this->action_handler->create_audio(
            $this->feature,
            $text,
            $provider_id,
            $config_json
        );
    }
}
