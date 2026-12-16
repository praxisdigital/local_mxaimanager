<?php

namespace local_mxaimanager\app\ai\provider\providers\interfaces;

defined('MOODLE_INTERNAL') || die();

/**
 * Optional provider-specific normalization after all response fragments are assembled.
 */
interface structured_response_normalizer
{
    /**
     * Normalize a structured response for the caller, or reject an invalid wire response.
     *
     * @param string $text Assembled response text.
     * @param array|null $schema The caller's original schema.
     * @param string|null $finishreason Final provider finish reason.
     * @return string Caller-facing response text.
     */
    public function normalize_structured_response(string $text, ?array $schema, ?string $finishreason): string;
}
