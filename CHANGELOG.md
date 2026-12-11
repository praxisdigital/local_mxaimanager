# Changelog

## 1.2.0 (2026-12-10)

### Added

- Azure Voice Live supports configurable Danish transcription with Azure Speech or MAI Transcribe 2. Features can inherit their provider's setting, choose a model explicitly, or use a recommendation based on the feature's effective conversation model.
- Azure Voice Live writes failure metadata for WebRTC signaling to the PHP server error log. The user-facing error stays generic, and diagnostics exclude credentials, SDP, conversation text, and raw response bodies.

### Changed

- Azure Voice Live conversation model and Azure standard voice are documented free-text settings. Existing defaults and feature-level inheritance are preserved.

### Fixed

- Deleting a feature now removes its action assignments. Legacy orphaned assignments no longer block provider deletion.
- Provider deletion and assignment saves now share a lock so a concurrent save cannot reference a deleted provider.
- Saving default-provider changes now applies the whole form in one transaction, so a failed assignment does not clear other defaults.
