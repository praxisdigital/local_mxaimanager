# Changelog

## Unreleased

### Added

- Azure Voice Live writes failure metadata for WebRTC signaling to the PHP server error log. The user-facing error stays generic, and diagnostics exclude credentials, SDP, conversation text, and raw response bodies.

### Changed

- Documented the five selectable Voice Live conversation models and their Danish Azure Speech settings. Added an integration test that checks that a non-default model selected in Moodle is saved and sent in the Azure signaling request.
