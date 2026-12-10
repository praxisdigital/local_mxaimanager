<?php

namespace local_mxaimanager\app\ai\provider\providers\interfaces;

defined('MOODLE_INTERNAL') || die();

/** Server-side WebRTC signaling for a live conversation. */
interface live_conversation {
    public function open_live_conversation(string $offer, string $instructions, string $opening, float $speed): string;
}
