<?php

namespace local_mxaimanager\app\exceptions;

defined('MOODLE_INTERNAL') || die();

/**
 * A provider failure classified without retaining the provider's response.
 */
class provider_failure extends invalid_provider_instance_response
{
    public function __construct(
        public readonly string $category,
        public readonly bool $retryable,
        public readonly ?int $retry_after = null,
        public readonly ?int $http_status = null,
    ) {
        parent::__construct('Provider request failed: ' . $category);
    }

    /**
     * Inspect a POST result before decoding it or handling provider-specific errors.
     *
     * 400 and 422 are left to the caller, except for recognized machine codes,
     * so explicit unsupported-tool responses can retain their existing handling.
     */
    public static function check(\curl $curl, mixed $response): void
    {
        $info = $curl->get_info();
        $status = is_array($info) ? (int) ($info['http_code'] ?? 0) : 0;
        $httpstatus = $status > 0 ? $status : null;
        if ($curl->get_errno() === 28) { // CURLE_OPERATION_TIMEDOUT.
            throw new self('timeout', true, null, $httpstatus);
        }
        if ($status < 400) {
            return;
        }

        $json = is_string($response) ? json_decode($response, true) : $response;
        $error = is_array($json) && is_array($json['error'] ?? null) ? $json['error'] : [];
        $codes = [$error['code'] ?? null, $error['type'] ?? null];
        if (in_array('context_length_exceeded', $codes, true)) {
            throw new self('context_exceeded', false, null, $httpstatus);
        }
        if (in_array('insufficient_quota', $codes, true) || in_array('billing_hard_limit_reached', $codes, true)) {
            throw new self('quota', false, null, $httpstatus);
        }
        if ($status === 400 || $status === 422) {
            return;
        }
        if ($status === 429 || in_array($status, [500, 502, 503, 504], true)) {
            $retryafter = self::retry_after($curl->getResponse());
            throw new self($status === 429 ? 'rate_limit' : 'server_error',
                $retryafter === null || $retryafter <= 60, $retryafter, $httpstatus);
        }
        if ($status === 401 || $status === 403) {
            throw new self('auth', false, null, $httpstatus);
        }
        if ($status >= 500 && $status <= 599) {
            throw new self('server_error', false, null, $httpstatus);
        }
        throw new self('provider_error', false, null, $httpstatus);
    }

    /** Return a valid Retry-After delay in seconds, if supplied. */
    private static function retry_after(mixed $headers): ?int
    {
        if (!is_array($headers)) {
            return null;
        }
        foreach ($headers as $name => $value) {
            if (!is_string($name) || strcasecmp($name, 'Retry-After') !== 0 || !is_string($value)) {
                continue;
            }
            $value = trim($value);
            if (preg_match('/^\d{1,9}$/D', $value)) {
                return (int) $value;
            }
            // HTTP-date is a standard Retry-After form, not arbitrary provider text.
            $date = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('GMT'));
            if ($date !== false && $date->format('D, d M Y H:i:s \G\M\T') === $value) {
                return max(0, $date->getTimestamp() - time());
            }
        }
        return null;
    }
}
