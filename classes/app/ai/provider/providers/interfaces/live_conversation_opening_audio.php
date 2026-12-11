<?php

namespace local_mxaimanager\app\ai\provider\providers\interfaces;

defined('MOODLE_INTERNAL') || die();

/** A live conversation provider that can synthesize its opening as raw MP3 audio. */
interface live_conversation_opening_audio extends live_conversation {
    public function synthesize_opening(string $opening, float $speed): string;
}
