# Name: Moxis AI Manager

local_mxaimanager

## Description

This plugin is for using AI features in Moodle. You will be able to manage specific settings for AI usage in Moodle.

## Admin settings

None

## Setup

Normal installation

## Capabilities

None

## Usage in other plugins

This plugin provides a way to register AI features and their actions, as well as a handler to use these features.

### Registering AI Features & their actions

To register AI features & their actions in your plugin (usually placed in `db/install.php` and/or `db/upgrade.php`, you
can use the following code snippet:

```php
global $DB;

$transaction = $DB->start_delegated_transaction();
try {
    $base_factory = \local_mxaimanager\app\factory::make();

    /** Register an AI Feature **/
    $component = 'core'; // The component where the feature belongs, e.g., 'core', 'mod_forum', etc.
    $feature_name_identifier = 'chat'; // Language string identifier for name. Make sure to add it in your component's lang file.
    $description_identifier = 'feature_chat_description'; // Language string identifier for description. Make sure to add it in your component's lang file.
    $feature = $base_factory->ai()->feature()->entity();
    $feature->set_component($component);
    $feature->set_name_identifier($feature_name_identifier);
    $feature->set_description_identifier($description_identifier);
    $feature->set_id($base_factory->ai()->feature()->repository()->insert($feature));

    /** Register an AI Feature's actions **/
    $feature_actions = [
        $base_factory->ai()->feature()->action()->entity()
            ->set_feature_id($feature->get_id())
            ->set_action_interface(\local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion::class);
        $base_factory->ai()->feature()->action()->entity()
            ->set_feature_id($feature->get_id())
            ->set_action_interface(\local_mxaimanager\app\ai\provider\providers\interfaces\create_embedding::class);
    ];
    foreach ($feature_actions as $feature_action) {
        $base_factory->ai()->feature()->action()->repository()->insert($feature_action);
    }
    $transaction->allow_commit();
} catch (\Throwable $e) {
    $transaction->rollback($e);
}
```

### AI Usage

To use the AI features you've registered, you can use the following code snippet:

```php
$base_factory = \local_mxaimanager\app\factory::make();

/** Feature usage **/
$component = 'core';
$feature_name_identifier = 'chat';
$feature = $base_factory->ai()->feature()->repository()->get_by_component_and_name_identifier(
    $component,
    $feature_name_identifier
);
$feature_handler = $base_factory->ai()->feature()->handler($feature);

/** Chat completion **/
$messages = [
    new \local_mxaimanager\app\ai\provider\message('system', 'You are only able to respond in JSON format.'),
    new \local_mxaimanager\app\ai\provider\message('user', 'Generate a list of three random colors.')
];
$response = $feature_handler->chat_completion($messages);

/** Create embedding **/
$input = 'Moodle is a learning platform designed to provide educators, administrators and learners with a single robust, secure and integrated system to create personalized learning environments.';
$dimension = 1536;
$embedding = $feature_handler->create_embedding(
    $input,
    $dimension
);

var_dump([
    'chat_completion' => [
        'messages' => $messages,
        'response' => $response
    ],
    'embedding' => [
        'input' => $input,
        'dimension' => $dimension,
        'response' => $embedding
    ]
]);
die();

```

### Tool-capable chat

`$feature_handler->complete(new tool_chat_request($messages, $tools, $binding))` uses the configured chat
provider without changing the existing `chat_completion` API. Tools are flat definitions:
`['name' => 'lookup', 'description' => '...', 'parameters' => $jsonschema]`. Messages are
arrays with `role` and `content`; assistant tool calls use `tool_calls` entries with `id`,
`name` and object-valued `arguments`. A tool result has role `tool`, its `tool_call_id`,
`name` and `content`.

A successful `tool_chat_turn` exposes `text`, `calls` (in the same canonical call format),
an opaque `binding`, finish reason and token counts. Both types are in
`local_mxaimanager\app\ai\provider`. Pass the binding back on every later turn of that tool
conversation. A changed or unavailable provider or effective configuration raises an error
rather than switching providers. `complete` returns a `tool_chat_turn` or throws: an absent
adapter raises `invalid_provider_instance_configuration`, and an explicit provider rejection
of tool support raises `unsupported_tool_completion` (a subclass of
`invalid_provider_instance_response`). Other provider errors also raise exceptions. Rejections
are not cached. Tool completion responses that pass transport validation are logged before their finish
reason is checked. Truncated or failed finish reasons are rejected without continuation. Transport errors
and responses rejected during validation do not produce a usage record.

### Detailed chat completions

The feature handler also exposes additive APIs for callers that need completion metadata:

```php
use local_mxaimanager\app\ai\provider\completion_options;

$options = new completion_options();
$result = $feature_handler->chat_completion_detailed($messages, false, null, $options);
// For a tool-capable request:
$toolresult = $feature_handler->complete_detailed($request, $options);
$capabilities = $feature_handler->completion_capabilities();
```

`chat_completion_detailed(array $messages, bool $json_mode = false, ?array $json_schema = null,
?completion_options $options = null)` and `complete_detailed(tool_chat_request $request,
?completion_options $options = null)` return a `completion_result`. Its `text`, `finish_reason`,
`duration_ms`, and `request_count` describe the completion. Its `usage` contains nullable
`input_tokens`, `output_tokens`, `cached_input_tokens`, and `reasoning_tokens`; a nullable
`turn` contains the `tool_chat_turn` for tool calls. `completion_capabilities()` returns a
`completion_capabilities` object. These DTOs are in `local_mxaimanager\app\ai\provider`.

`completion_options` supports `max_continuations` (0–10, default 10), nullable `max_output_tokens`,
`timeout_seconds`, `cache_key`, `cache_retention`, and `parallel_tool_calls` (default false).
Providers may optionally implement `providers\interfaces\configurable_chat::with_options` to
support timeout and output limits per HTTP request. OpenAI supports cache routing and retention
(`in-memory` or `24h`); OpenAI and Mistral support requesting parallel calls. These are
transport capabilities, not guarantees that a given model accepts the options or hits a cache.
Callers still own execution and authorization of each tool call. Existing completion methods
and their signatures remain unchanged.

For per-request observation, `completion_options(on_request: $callback)` accepts a closure
`function(bool $continuation, ?int $inputbytes = null): ?\Closure`. It runs immediately before each provider request
(including native tool requests and JSON continuations); only continuations receive `true`.
The optional second argument is the UTF-8 byte length of canonical JSON for the logical
messages and optional response schema or tools, not the provider wire payload. It includes
resent messages on each continuation and is null if encoding fails. Existing one-argument
observers remain supported; no input contents are passed to the observer.
Its optional returned closure is called once after that request with `?completion_usage`:
usage for a response, or `null` if unavailable, including on failure. Observer exceptions
are ignored and do not change provider errors or retry behavior. Observers are not passed
to provider configuration or logged.

Provider failures can be reported as `local_mxaimanager\app\exceptions\provider_failure`, a subclass of
`invalid_provider_instance_response`. It exposes `category`, `retryable`, `retry_after`,
and `http_status` for callers handling failures.

## Providers

Configure provider instances under the plugin manage providers UI. Built-in types: OpenAI, Mistral, Nebius, Ollama, ElevenLabs.

### OpenAI

Supports chat completion, embeddings, image generation, audio transcription, and text-to-speech (`create_audio`).

- Default base URL: `https://api.openai.com`
- Required config: `base_url`, `api_key`, `chat_model`, `embedding_model`, `image_model`, `transcription_model`, `tts_model`
- Optional TTS: `tts_voice` (default `alloy`), `tts_format` (default `mp3`)

Example models (see OpenAI docs for current availability):

- Chat: `gpt-4`, `gpt-3.5-turbo`
- Embedding: `text-embedding-3-small`, `text-embedding-3-large`
- Image: `dall-e-3`, `dall-e-2`
- Transcription: `whisper-1`
- TTS: `tts-1`, `tts-1-hd`

TTS voices allowlist (`TTS_ALLOWED_VOICES` in `classes/app/ai/provider/providers/openai.php`):

- `alloy`, `echo`, `fable`, `onyx`, `nova`, `shimmer`

TTS formats allowlist (`TTS_ALLOWED_FORMATS`):

- `mp3`, `opus`, `aac`, `flac`, `wav`, `pcm`

API notes:

- Chat/embeddings/images/transcription/TTS use OpenAI-compatible `/v1/...` endpoints
- Structured chat schemas with root `anyOf` are wrapped in a wire-only object
  because OpenAI does not accept that composition at the root. The completed
  response is unwrapped before returning caller data; incomplete or malformed
  envelopes raise an error instead of returning the wrapper.
- OpenAI native tool requests for `gpt-6-luna` set `reasoning_effort` to
  `none`, as required by that model when functions are present.
- Image generation requires base64 (`b64_json`); URL-only responses are not supported
- TTS returns raw audio bytes (not JSON)

### Mistral

Supports chat completion, embeddings, and audio transcription.

- Default base URL: `https://api.mistral.ai`
- Required config: `base_url`, `api_key`, `chat_model`, `embedding_model`, `transcription_model`

Example models (see Mistral docs for current availability):

- Chat: `mistral-large`, `mistral-small`
- Embedding: `mistral-embed`
- Transcription: `mistral-whisper`

API notes:

- Chat/embeddings/transcription use OpenAI-style `/v1/...` paths on the Mistral host
- Embedding dimension is sent as `output_dimension` (not `dimensions`)

### Nebius

Supports chat completion and embeddings only. Text-to-image support was removed.

- Default base URL: `https://api.tokenfactory.nebius.com`
- Required config: `base_url`, `api_key`, `chat_model`, `embedding_model`
- Optional config: `max_tokens` (positive integer override; omitted, null or empty uses the current plugin default, currently `32000`)

Set **Maximum output tokens** on each Nebius provider instance in the manage providers UI,
or add `max_tokens` alongside `chat_model` in its existing `config.php` entry:

```php
$CFG->local_mxaimanager_preconfigured_providers = [
    [
        'name' => 'Nebius',
        'classname' => \local_mxaimanager\app\ai\provider\providers\nebius::class,
        'base_url' => 'https://api.tokenfactory.nebius.com',
        'api_key' => 'YOUR_API_KEY',
        'chat_model' => 'Qwen/Qwen3.8-27B',
        'embedding_model' => 'Qwen/Qwen3-Embedding-8B',
        'max_tokens' => 32000,
    ],
];
```

Preserve any other existing provider entries and options. Preconfigured providers remain read-only
in the UI; change their settings in `config.php`.

The limit applies to every chat-completion request using that provider, including JSON responses
and feature-specific chat models. It includes internal thinking and the final answer; thinking is
not disabled. This is a ceiling, not a fixed token charge: billing depends on actual usage.
The UI field is empty by default. Leave it empty (or clear an existing value) to inherit the current
plugin default at runtime, including future default changes. Saving an empty field does not pin
the provider to a numeric limit. In `config.php`, omit `max_tokens` or use `null` or an empty string
to inherit the default. An explicit number remains fixed until changed or cleared.
Existing providers without `max_tokens` automatically inherit the default. Choose a value supported by
the configured model, leaving room for input within its context window. Larger generations may
increase latency and require longer HTTP/infrastructure timeouts. Embeddings and other providers
are unaffected. This does not add text continuation or guarantee completion within the limit.

Example models (see Nebius docs for current availability):

- Chat: `Qwen/Qwen3-32B-fast`, `Qwen/Qwen3-30B-A3B-Instruct-2507`
- Embedding: `Qwen/Qwen3-Embedding-8B`

API notes:

- Uses OpenAI-compatible `/v1/chat/completions` and `/v1/embeddings`
- Embedding dimension is sent as `dimensions`

### Ollama

Supports chat completion and embeddings for self-hosted Ollama servers.

- Default base URL: none (set to your Ollama host, e.g. `http://localhost:11434`)
- Required config: `base_url`, `api_key`, `chat_model`, `embedding_model` (`api_key` is required by the form even if your Ollama setup does not enforce auth)

Example models (depend on what is pulled on the Ollama host):

- Chat: `llama2`, `vicuna`
- Embedding: `nomic-embed-text`

API notes:

- Uses native Ollama endpoints `/api/chat` and `/api/embed` (not `/v1`)
- JSON mode uses Ollama `format` (`json` or a JSON schema object)
- Chat requests are non-streaming (`stream: false`)

### ElevenLabs

Supports text-to-speech (`create_audio`) and Conversational AI helpers (agent create/signed URL/delete).

- Default base URL: `https://api.elevenlabs.io`
- Required config: `base_url`, `api_key`, `tts_voice` (ElevenLabs voice id), `tts_model`
- Optional TTS: `tts_format` (default `mp3_44100_128`)
- Form default for `tts_model` is `eleven_multilingual_v2`; config must still set it (not optional at runtime)

TTS `output_format` values come from the ElevenLabs Text-to-Speech API (`output_format` query parameter):

- Docs: https://elevenlabs.io/docs/api-reference/text-to-speech/convert
- Shape: `codec_sample_rate_bitrate` (default `mp3_44100_128`)

The provider allowlist (`TTS_ALLOWED_FORMATS` in `classes/app/ai/provider/providers/elevenlabs.php`) is a curated subset:

- `mp3_44100_128`, `mp3_44100_192`, `mp3_22050_32`
- `pcm_16000`, `pcm_22050`, `pcm_24000`, `pcm_44100`
- `ulaw_8000`

The API may expose additional formats (e.g. `opus_*`, `wav_*`, other `mp3_*`/`pcm_*`). Expanding support means updating that constant and tests. OpenAI TTS formats (`mp3`, `opus`, …) are separate and follow OpenAI’s API.

Provider-specific helpers (not standard action interfaces): `create_conversational_agent`, `get_signed_conversation_url`, `delete_conversational_agent`.

## GDPR

New usage logs contain metrics only: both JSON columns contain `{}` and no request or response
content is stored. The upgrade replaces historical session IDs with `legacy-cleared`; new rows
have random identifiers.
Exports use a separate path per usage row and omit session identifiers. The daily task
scrubs payloads at least seven days old, including pre-upgrade logs, retaining usage rows.

## Change log

* **1.1.3 (2026121400)**
    - Support root `anyOf` structured chat schemas through an OpenAI transport
      envelope while preserving the caller's response shape.
    - Set the required reasoning mode for native Luna tool calls.
    - Classify OpenAI image failures without exposing provider payloads or suggesting automatic retries.
    - Added detailed chat completion results, per-request options, capabilities, and structured provider failures without changing existing APIs.
    - Restricted new usage logs to metrics and added seven-day historical payload scrubbing; removed raw session logging.
    - Exposed optional per-dispatch observation and provider/model identity. Removed raw transport
      errors from provider exceptions and restricted usage export/deletion to approved user contexts.
* **1.1.2 (2026111100)**
    - Added a configurable Nebius chat output-token limit in provider settings and `$CFG->local_mxaimanager_preconfigured_providers`, defaulting to 32,000 tokens while retaining thinking.
    - Secured provider deletion: login and configuration permissions are checked before deletion, and confirmation requires POST data with a valid session token.
* **1.1.1 (2026101600)**
    - Fixed the Mistral provider failing on reasoning models (e.g. mistral-large-4, zai-glm-5-3), which return message content as a list of chunks instead of a string
* **1.1.0 (2026082700)**
    - Added Elevenlabs AI provider
* **1.0.6 (2026081100)**
    - Fixed bug with providers using chat completion and sending multiple system role messages in the messages array
* **1.0.5 (2026040700)**
    - Removed support for text-to-image generation in nebius AI provider.
* **1.0.4 (2026011200)**
    - Added support for AI usage logging.
    - Added support for AI image generation.
    - Added support for AI audio transcription.
* **1.0.3 (2026010800)**
    - Added support for JSON schema validation for AI provider responses.
* **1.0.2 (2025120400)**
    - Added support for predefined AI providers.
    - Added a nebius AI provider.
* **1.0.1 (2025111900)**
    - Implemented vector API
* **1.0.0 (2025100100)**
    - Initial commit.
