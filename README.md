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

Registration without an explicit provider ID can run inside a transaction as shown above. To assign a stored provider
(a positive provider ID) or delete one, call the repository outside any existing transaction. The repository holds
a provider-specific Moodle lock until its own transaction commits.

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

## Providers

Configure provider instances under the plugin manage providers UI. Built-in types: OpenAI, Mistral, Nebius, Ollama, ElevenLabs, Azure Voice Live.
Leaving an action's default unset lets a provider configured with `default_unless_explicitly_set` supply the default.

### Azure Voice Live

Create an Azure Voice Live provider and enter the HTTPS base URL. Use a resource hostname under
`.services.ai.azure.com` or `.cognitiveservices.azure.com`, or a regional endpoint such as
`https://swedencentral.api.cognitive.microsoft.com/`. Do not add a path, query, port, or credentials to the URL.

Enter the required resource key in **Azure API key**. Like other providers, Azure Voice Live stores
the key unencrypted in the provider configuration and shows the saved value to users who can edit
the provider. To rotate the key, edit the provider and save a replacement.

Enter a Voice Live conversation model ID, such as `gpt-4.1-mini` (default) or `gpt-realtime`, and an Azure standard
voice name, such as `da-DK-ChristelNeural` (default) or `da-DK-JeppeNeural`.
Check [Voice Live model availability for your Azure resource region](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/regions?tabs=voice-live#llm-availability-and-processing-scope)
and test Danish speech and playback before using a new model with learners.

The provider's transcription setting offers **Recommended**, `azure-speech` (`da-DK`), and `mai-transcribe-2` (`da`).
Recommended uses MAI Transcribe 2 for GPT Realtime models and Azure Speech for other models, preserving the previous
default for GPT-4.1 and GPT-4o configurations. Refer to the
[Voice Live 2026-07-15 compatibility reference](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/voice-live-api-reference-2026-07-15#realtimeaudioinputtranscriptionsettings)
for supported combinations. The plugin rejects known incompatible pairs; Azure determines the availability of other model IDs.

The pause defaults to 500 ms. A feature can override the model, voice, and pause or leave them blank to inherit.
You can use Azure Voice Live as the default provider for the action or select it on a feature page.
Select it explicitly on the feature page to override transcription.
Choose **Use provider default** to inherit its setting, **Recommended for the conversation model** to select automatically
even if the provider has an explicit setting, or choose `azure-speech` or `mai-transcribe-2` directly.
The feature form validates the effective conversation and transcription models together.

Consumers register the `interfaces\live_conversation` action and call
`$featurehandler->resolve_live_conversation()`. It returns `null` only if no provider is configured;
otherwise `open_live_conversation($offer, $instructions, $opening, $speed)` returns an SDP answer
or throws on invalid configuration or signaling failure. The signaling response does not include the
Azure key. Signaling requests and responses are not written to AI Manager usage logs; Azure handles
audio and transcription during the live session. Site administrators should assess Azure data processing separately.

If WebRTC signaling fails, look for `Azure Voice Live signaling failed` in the PHP server error log.
The entry includes the model, failure reason, HTTP status, cURL error number, and Azure error code and request ID
when available. `http_status=0` means no HTTP status was available. The entry does not include credentials,
SDP, conversation text, or the raw Azure response.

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

None

## Change log

See [CHANGELOG.md](CHANGELOG.md) for technical change notes.

* **1.2.0 (2026121000)**
    - Added the Azure Voice Live provider and live conversation action.
* **1.1.3 (2026120900)**
  - Elasticsearch nearest-neighbor searches now honor the same inclusion and exclusion filters as regular queries.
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
