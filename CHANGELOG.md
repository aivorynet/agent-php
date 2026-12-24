# Changelog

All notable changes to the AIVory Monitor PHP Agent will be documented in this file.

This project adheres to [Semantic Versioning](https://semver.org/).

## [0.2.0] - 2026-12-23

### Added
- `Agent::flush($timeout = 3.0)`; the agent flushes after an uncaught error and on shutdown
- Removal of secrets from messages, variables and context before the send

### Changed
- Reconnect has no attempt limit (backoff up to 60 s) and does not sleep in the host process
- Default variable depth is 3, with a limit of 1000 values

### Fixed
- The agent did not load: invalid property types in `ExceptionCapture`
- Queued errors were not sent in scripts that did not call `processMessages()`
- Messages were lost on write errors and lost connections
- PHP errors and fatal errors raised an "uninitialized property" error in the agent
- An uncaught exception kept no error output and no error exit code
- The error handler captured errors that `@` hides
- `uninstall()` could remove a handler of the host
- Two errors from two places could count as one

## [0.1.2] - 2026-04-02

### Fixed
- Updated WebSocket endpoint from `/monitor/agent` to `/ws/agent`
- Fixed `scheduleReconnect()` to actually perform reconnection after delay (was dead code)

## [0.1.1] - 2026-02-27

### Changed
- Updated WebSocket endpoint to `wss://api.aivory.net/monitor/agent`

## [0.1.0] - 2026-02-16

### Added
- Automatic exception capture via set_exception_handler
- Shutdown function registration for fatal error capture
- Manual exception capture API
- WebSocket transport to AIVory backend
- PSR-4 autoloading under AIVory\Monitor namespace
- Configurable sampling rate and capture depth
- Environment variable and programmatic configuration
- PHP 8.0+ support
