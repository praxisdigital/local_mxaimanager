<?php

namespace local_mxaimanager\app\ai\provider\providers;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\completion_options;
use local_mxaimanager\app\exceptions\provider_failure;

/** Per-completion configuration shared by the chat providers. */
trait chat_options
{
    private ?completion_options $completion_options = null;

    public function with_options(completion_options $options): static
    {
        $provider = clone $this;
        $provider->completion_options = $options;
        return $provider;
    }

    /** POST with an isolated curl when applying a timeout; Moodle curl retains POST options. */
    private function post_chat(string $url, string $body): mixed
    {
        $original = $this->curl;
        $timeout = $this->completion_options?->timeout_seconds;
        if ($timeout !== null) {
            $this->curl = clone $original;
        }
        try {
            $response = $timeout === null
                ? $this->curl->post($url, $body)
                : $this->curl->post($url, $body, ['CURLOPT_TIMEOUT' => $timeout]);
            provider_failure::check($this->curl, $response);
            return $response;
        } finally {
            $this->curl = $original;
        }
    }
}
