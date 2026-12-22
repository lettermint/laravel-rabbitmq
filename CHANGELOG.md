# Changelog

This file records notable changes. The project uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Unreleased

- Fix `rabbitmq:probe` jobs that fail with `No "message_id" property` when the worker published a job before.
- Confirm the jobs of `Queue::bulk()`, `Bus::batch()` and `pushBatch()` together instead of one by one. A failed job no longer stops the jobs after it. Failures are reported per job in one `BulkPublishException`.
- Report a timeout while a channel is opened as a `ConnectionException`, like other connection failures.
- Keep consumers running when the queue restart marker can't be read from the cache, for example during a Redis failover. Previously the error stopped the consumer process.
- Add optional, bounded batch consumption with typed per-item outcomes and individual broker settlement.
- Isolate consumer tests from shared test-process memory and verify memory-limit shutdown.
- Update the changelog through a dedicated deploy key and backfill missing published releases.
- Simplify installation instructions and move operating details into linked guides.
- Add a Retry all action to the Filament dead-letter page that replays every message in the queue, not only the 100 in the table.
- Send one summary notification for Filament bulk retry and bulk forget. One notification per record exceeded the Livewire call limit and caused a server error.

## 1.3.1 - 2026-09-07

- Separate broker settlement from Laravel job flags. Stop or recover after settlement failure.
- Confirm retries before acknowledgement and keep retries within the originating queue.
- Retain malformed deliveries and keep optional failure-history errors visible.
- Use durable quorum TTL queues for delays. Keep existing classic delay queues until they drain. Refuse unsafe quorum queue cleanup.
- Verify effective DLQ retention policies before inspection. Bound scans and replay results. Report incomplete and uncertain outcomes in the CLI and Filament page.
- Preserve Laravel retries, deadlines, middleware, unique locks, chains, batches, restart, and maintenance behavior.
- Add local worker status, timeout and settlement events, shared operator audit events, and current-run probe completion.
- Stop heartbeat helpers after forced worker termination. Bound connection I/O defaults and recovery.
- Require a pinned three-broker test fixture for broker failure tests. See the [upgrade guide](docs/operations.md#upgrade-and-worker-health) for upgrade requirements.

[Release notes](https://github.com/lettermint/laravel-rabbitmq/releases/tag/v1.3.1)

## 1.3.0 - 2026-08-23

- Improve the Filament dead-letter queue tools. [#41](https://github.com/lettermint/laravel-rabbitmq/pull/41)

[Release notes](https://github.com/lettermint/laravel-rabbitmq/releases/tag/v1.3.0)

## 1.2.1 - 2026-08-23

- Support backoff values stored in Laravel job payloads. [#40](https://github.com/lettermint/laravel-rabbitmq/pull/40)
- Update the checkout action to version 7. [#39](https://github.com/lettermint/laravel-rabbitmq/pull/39)

[Release notes](https://github.com/lettermint/laravel-rabbitmq/releases/tag/v1.2.1)

## 1.2.0 - 2026-08-22

- Compile topology attributes for runtime use. [#38](https://github.com/lettermint/laravel-rabbitmq/pull/38)

[Release notes](https://github.com/lettermint/laravel-rabbitmq/releases/tag/v1.2.0)

## 1.1.0 - 2026-08-22

### Added

- Added a configurable driver name and a physical topology prefix.
- Added an explicit topology registry and strict unknown-queue checks.
- Added validated dynamic routing with `HasRoutingKey`.
- Added mandatory publishing, publisher confirmations, returned-message checks, negative-confirmation checks, and confirmation timeouts.
- Added durable classic TTL queues for delayed jobs and released jobs.
- Added bounded connection recovery and channel rebuilds.
- Added optional multiple-queue consumption and single-active-consumer topology.
- Added `rabbitmq:audit`, `rabbitmq:probe`, and safe broker round-trip diagnostics.
- Added publish, release, retry, dead-letter, replay, probe, and recovery events.
- Added structured queue lifecycle logs.
- Added an optional Filament 5 page for RabbitMQ dead-letter inspection, retry, forget, and bulk actions.
- Added Laravel 13, PHP 8.5, Pest 4, and RabbitMQ 4.2 test coverage.

### Changed

- Main queues and dead-letter queues use durable quorum queues by default.
- Quorum queues use `reject-publish` and at-least-once dead lettering.
- The consumer delegates job execution to Laravel `Worker`.
- Laravel attempts are separate from RabbitMQ broker delivery count.
- Release and replay keep message properties, payload, headers, and routing data.
- Replay publishes and confirms a replacement before it acknowledges the source dead-letter message.
- Health checks perform a real broker operation.
- Attribute discovery runs only in console processes.
- Documentation now states the at-least-once delivery model and monitoring limits.

### Removed

- Removed the dependency on the archived RabbitMQ delayed-message plug-in.
- Removed the default TTL from final dead-letter messages.
- Removed unsupported Prometheus, atomic batch, strict FIFO, and exactly-once implications from the documentation.

## 1.0.0 - 2026-01-02

### Added

- Added the first stable package release.
- Added the Laravel RabbitMQ connector and queue implementation.
- Added attribute-based topology, dead-letter commands, priority support, quorum queues, a circuit breaker, and worker commands.

## 0.2.0 - 2025-12-22 (pre-release)

Pre-release. [Changes since 0.1.1](https://github.com/lettermint/laravel-rabbitmq/compare/0.1.1...0.2.0).

[Release notes](https://github.com/lettermint/laravel-rabbitmq/releases/tag/0.2.0)

## 0.1.1 - 2025-12-21 (pre-release)

Pre-release. [Changes since 0.1](https://github.com/lettermint/laravel-rabbitmq/compare/0.1...0.1.1).

[Release notes](https://github.com/lettermint/laravel-rabbitmq/releases/tag/0.1.1)

## 0.1 - 2025-12-21 (pre-release)

- Update the Pint action to version 2.6. [#3](https://github.com/lettermint/laravel-rabbitmq/pull/3)

[Release notes](https://github.com/lettermint/laravel-rabbitmq/releases/tag/0.1)
