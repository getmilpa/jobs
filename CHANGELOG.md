# Changelog

## [0.1.0](https://github.com/getmilpa/jobs/compare/v0.2.1...v0.1.0) (2026-12-19)


### Features

* initial implementation of milpa/jobs (6d) ([d7e3ddc](https://github.com/getmilpa/jobs/commit/d7e3ddcbeee892fc7f377ce4503a6d518518e22c))
* **jobs:** expose bounded worker operations and atomic dead-letter retries ([#6](https://github.com/getmilpa/jobs/issues/6)) ([c2fa655](https://github.com/getmilpa/jobs/commit/c2fa655630eac09b3f02ec07a140b1a8c5955dac))


### Bug Fixes

* cite greenhouse decisions/0649 graduation contract ([976c5d8](https://github.com/getmilpa/jobs/commit/976c5d85b3b6b4080b06056a081a12af95887e57))
* **jobs:** guard boot-time store registration guidance in capability briefing ([#4](https://github.com/getmilpa/jobs/issues/4)) ([c4d029a](https://github.com/getmilpa/jobs/commit/c4d029a17e12a840688c27d97094efea5e7b9950))

## [0.2.1](https://github.com/getmilpa/jobs/compare/v0.2.0...v0.2.1) (2026-12-19)

### Bug Fixes

* Run the release guard directly when Release Please creates a release and exclude the publishing run from the wait.
* Reject incomplete checks or active workflows when the release guard times out.

## [0.2.0](https://github.com/getmilpa/jobs/compare/v0.1.2...v0.2.0) (2026-12-17)

### Features

* Inspect the queue with `jobs:status` and `jobs:dlq:list`. Run a single bounded batch with `jobs:work` and retry a specific dead letter with `jobs:dlq:retry`. These operations resolve application services on demand from the CLI, TUI and MCP.
* The in-memory and file stores implement `DeadLetterRequeueInterface` without changing `JobStoreInterface`. Retries preserve the job identity and idempotency key. A missing or active ID leaves the queue and dead letter unchanged.

### Bug fixes

* The file store checks the exclusive lock, full write and atomic rename before confirming a change. Failed writes leave the original queue in place.

## [0.1.2](https://github.com/getmilpa/jobs/compare/v0.1.1...v0.1.2) (2026-12-15)


### Bug Fixes

* **jobs:** guard boot-time store registration guidance in capability briefing ([#4](https://github.com/getmilpa/jobs/issues/4)) ([c4d029a](https://github.com/getmilpa/jobs/commit/c4d029a17e12a840688c27d97094efea5e7b9950))

## [0.1.1](https://github.com/getmilpa/jobs/compare/v0.1.0...v0.1.1) (2026-12-15)


### Bug Fixes

* cite greenhouse decisions/0649 graduation contract ([976c5d8](https://github.com/getmilpa/jobs/commit/976c5d85b3b6b4080b06056a081a12af95887e57))

## 0.1.0 (2026-12-15)


### Features

* initial implementation of milpa/jobs (6d) ([d7e3ddc](https://github.com/getmilpa/jobs/commit/d7e3ddcbeee892fc7f377ce4503a6d518518e22c))
