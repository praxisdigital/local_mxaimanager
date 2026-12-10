# Changelog

## Unreleased

### Added

- Azure Voice Live supports configurable Danish transcription with Azure Speech or MAI Transcribe 2, including model-aware recommendations and validation.
- Azure Voice Live writes failure metadata for WebRTC signaling to the PHP server error log. The user-facing error stays generic, and diagnostics exclude credentials, SDP, conversation text, and raw response bodies.

### Changed

- Azure Voice Live conversation model and Azure standard voice are documented free-text settings. Existing defaults and feature-level inheritance are preserved.
