# Changelog

All notable changes to this project will be documented in this file.

## Table of contents

- [[Unreleased]](#unreleased)
- [[2.5.0] - 2026-12-14](#250---2026-12-14)
- [[2.4.1] - 2026-11-29](#241---2026-11-29)
- [[2.4.0] - 2026-11-29](#240---2026-11-29)
- [[2.3.0] - 2026-11-29](#230---2026-11-29)
- [[2.2.0] - 2026-11-28](#220---2026-11-28)
- [[2.1.0] - 2026-11-21](#210---2026-11-21)
- [[2.0.0] - 2026-11-21](#200---2026-11-21)
- [[1.18.1] - 2026-11-21](#1181---2026-11-21)
- [[1.18.0] - 2026-11-20](#1180---2026-11-20)
- [[1.17.0] - 2026-11-19](#1170---2026-11-19)
- [[1.16.1] - 2026-11-16](#1161---2026-11-16)
- [[1.16.0] - 2026-11-13](#1160---2026-11-13)
- [[1.15.1] - 2026-11-13](#1151---2026-11-13)
- [[1.15.0] - 2026-11-11](#1150---2026-11-11)
- [[1.14.1] - 2026-11-11](#1141---2026-11-11)
- [[1.14.0] - 2026-11-11](#1140---2026-11-11)
- [[1.13.0] - 2026-11-10](#1130---2026-11-10)
- [[1.12.0] - 2026-11-09](#1120---2026-11-09)
- [[1.11.0] - 2026-11-04](#1110---2026-11-04)
- [[1.10.0] - 2026-10-27](#1100---2026-10-27)
- [[1.9.0] - 2026-10-25](#190---2026-10-25)
- [[1.8.0] - 2026-10-20](#180---2026-10-20)
- [[1.7.0] - 2026-10-16](#170---2026-10-16)
- [[1.6.0] - 2026-10-14](#160---2026-10-14)
- [[1.5.0] - 2026-10-13](#150---2026-10-13)
- [[1.4.0] - 2026-10-13](#140---2026-10-13)
- [[1.3.0] - 2026-10-13](#130---2026-10-13)
- [[1.2.0] - 2026-10-13](#120---2026-10-13)
- [[1.1.19] - 2026-10-13](#1119---2026-10-13)
- [[1.1.18] - 2026-10-09](#1118---2026-10-09)
- [[1.1.17] - 2026-09-27](#1117---2026-09-27)
- [[1.1.16] - 2026-09-24](#1116---2026-09-24)
- [[1.1.15] - 2026-08-24](#1115---2026-08-24)
- [[1.1.14] - 2026-08-19](#1114---2026-08-19)
- [[1.1.13] - 2026-08-19](#1113---2026-08-19)
- [[1.1.12] - 2026-08-18](#1112---2026-08-18)
- [[1.1.11] - 2026-07-29](#1111---2026-07-29)
- [[1.1.10] - 2026-07-29](#1110---2026-07-29)
- [[1.1.9] - 2026-07-28](#119---2026-07-28)
- [[1.1.8] - 2026-07-28](#118---2026-07-28)
- [[1.1.7] - 2026-07-28](#117---2026-07-28)
- [[1.1.6] - 2026-07-28](#116---2026-07-28)
- [[1.1.5] - 2026-07-28](#115---2026-07-28)
- [[1.1.4] - 2026-07-27](#114---2026-07-27)
- [[1.1.3] - 2026-07-23](#113---2026-07-23)
- [[1.1.2] - 2026-07-22](#112---2026-07-22)
- [[1.1.1] - 2026-07-16](#111---2026-07-16)
- [[1.1.0] - 2026-07-14](#110---2026-07-14)
- [[1.0.5] - 2026-07-14](#105---2026-07-14)
- [[1.0.4] - 2026-07-14](#104---2026-07-14)
- [[1.0.3] - 2026-07-14](#103---2026-07-14)
- [[1.0.2] - 2026-07-14](#102---2026-07-14)
- [[1.0.1] - 2026-07-14](#101---2026-07-14)
- [[1.0.0] - 2026-07-14](#100---2026-07-14)

## [Unreleased]

## [2.5.0] - 2026-12-14

### Added

- Runtime settings through a provider port (REQ-RUNTIME-004): `Nowo\AuditKitBundle\Settings\AuditKitConfigProviderInterface::current(): AuditKitConfig`
  serves `action_log.purge.older_than_days` and `action_log.purge.batch_size`. `nowo:audit-kit:action-log:purge` asks it
  on every run, so a value saved in the database applies to the next run without a cache clear or a worker restart.
  The retention deletes data, so it fails closed: an invalid value or an unreadable store makes the purge refuse to
  run (nothing deleted). The batch size is clamped to 1..100000.
- `ConfiguredAuditKitConfigProvider` (default: the bundle configuration, the 2.4 behaviour) and, with the new env-only
  `runtime_settings.source: instance_settings`, `InstanceSettingsAuditKitConfigProvider` and the `audit_kit` Instance
  Settings section (7 languages). A host can alias the port to its own provider instead.
- `AuditKitSettings::SETTINGS` / `settings()` / `runtimeKeys()`: every env-style setting with its type, default, secret
  flag and env-only flag; docs/CONFIGURATION.md has the same table. `action_log.purge.actions` (the scope of the
  deletion) and `action_log.scope_context_key` are env-only.
- `conflict` with `nowo-tech/instance-settings-bundle` < 1.25 and a `suggest` entry for it.
- `PurgeActionLogCommand` takes an optional trailing `?AuditKitConfigProviderInterface $settings` constructor argument;
  without it the constructor defaults apply as before (no BC break). The `--older-than-days` and `--batch-size`
  options no longer show a fixed default in `--help`: the default is read on every run.

### Changed

- Dependency updates (2026-12) and the code/test fixes the new tool versions require; no runtime change.
- Demo: Symfony 8.2.
- `InstanceSettingsAuditKitConfigProvider` floors a stored `purge_older_than_days` at the configured
  `action_log.purge.older_than_days` (`max(stored, configured)`); a settings admin can lengthen the retention but no
  longer purge audit rows earlier than the operator's policy (ZJR-M1). A configured retention that is null or unreadable
  keeps the retention null, so the purge refuses to run.

[2.5.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v2.5.0

## [2.4.1] - 2026-11-29

### Fixed

- ZES-v-I2: while inactive, the production guard of an unsigned chain refused a `checkpoint()` with a delete (and the purge) whenever the chain had entries. It now fires only when a sealed row is still in the action log, i.e. when the delete could remove one (it fails closed: the delete is opaque, so any such row counts). A chain whose sealed rows are all gone no longer holds back retention.

### Changed

- ZES-v-I1: the `sealing.active` help text (`config:dump-reference`) said "checkpoint() only runs the delete"; it now says that a checkpoint with a delete goes through the database writer under the seal lock and is recorded.

### Tests

- ZES-v-I3: a host-defined `env(AUDIT_SEAL_ACTIVE)` parameter overrides the bundle default.

[2.4.1]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v2.4.1

## [2.4.0] - 2026-11-29

### Added

- `nowo_audit_kit.sealing.active` (default `true`, env-capable: `'%env(bool:AUDIT_SEAL_ACTIVE)%'`): runtime switch of the hash chain while `sealing.enabled` (compile time) is on. While inactive nothing is sealed, verified or anchored (no-op results), `AuditChainReaderInterface::enabled()` is `false` and the reader answers an empty chain; deletes through `checkpoint()` (also `nowo:audit-kit:action-log:purge`) and `redact()` / `redactInvolving()` keep working under the seal lock and record the sealed rows they remove or mark, so the chain verifies once active again. The bundle defines `env(AUDIT_SEAL_ACTIVE): 'true'` unless the host defines that parameter. See [SEALING.md](SEALING.md#runtime-switch).
- `nowo_audit_kit.sealing.signing.allow_unsigned` (default `false`): production guard. With `signing.algorithm: none` (and no `signing.service`) and `kernel.debug` false, every active call that writes or verifies chain entries throws `Nowo\AuditKitBundle\Seal\SealNotReadyException` with an explanation, and so do erasure and deletes (active or not) when they would write a chain entry; `true` keeps the 2.3 behaviour (warning `audit.chain.unsigned` only). Dev and test (`kernel.debug` true) are unchanged. **Behaviour change** for production hosts with an unsigned chain: see [UPGRADING](UPGRADING.md#to-240).
- `nowo:audit-kit:verify` (also `--anchor`) and `nowo:audit-kit:anchor` exit **3** with a warning while the chain is inactive, and print no result or anchor; `--allow-inactive` keeps exit 0. The ports log the warning `audit.chain.inactive` on inactive verify, anchor-verify and anchor calls.
- SEALING.md "Messenger": transport, retry, failure-transport and idempotency policy of `SealAuditChainMessage` / `VerifyAuditChainMessage` (REQ-MSG-001); both handlers carry `#[AsMessageHandler]`. `SealNotReadyException` implements Messenger's `UnrecoverableExceptionInterface` (when symfony/messenger is installed), so a misconfigured chain is not retried.
- SEALING.md "Production guard": a deploy smoke step (`nowo:audit-kit:verify --limit=1`) to catch the guard at deploy time.
- Baseline spec: `FR-SEAL-001..012`; the code inventory maps all 147 production files (REQ-SPECKIT-001/003).

### Fixed

- Pre-tag audit ZES (no GHSA: every item is new in 2.4.0):
  - ZES-AK-M1: the production guard refused `redact()` / `redactInvolving()` while the chain was inactive, even with an empty seal table, and its message recommended `sealing.active: false`. Redaction is now guarded only when it would append a redaction entry (a refused one rolls its marks back), and the message no longer offers the runtime switch as a way out.
  - ZES-AK-L1: `verify`, `verify --anchor` and `anchor` reported success while the chain was inactive (exit 0, any anchor matched). They now warn and exit 3.
  - ZES-AK-L2: a delete through `checkpoint()` (and the purge) while inactive ran without the seal lock and wrote no entry, and the documented repair approved every missing row. It now records the sealed rows it removes, under the lock, like redaction; the production guard runs before the delete only when the chain has entries. A fleet with mixed `active` values (web inactive, cron active) keeps a verifiable chain.
  - ZES-AK-L3: `SealNotReadyException` was retried by Messenger before reaching the failure transport.
  - ZES-AK-I1: with `active: '%env(bool:AUDIT_SEAL_ACTIVE)%'` and the variable unset, every service injecting a chain port failed to build.
- `sealing.enabled` from an env var (`'%env(bool:...)%'`) is now a clear container error pointing to `sealing.active`: it is read when the container is compiled, so an env placeholder could never switch the chain off.

### Changed

- With `sealing.enabled: true` the chain ports resolve to `Nowo\AuditKitBundle\Seal\SwitchableAuditChain` (over the DBAL services) instead of the DBAL services directly.
- SEALING.md states that nothing in the kit seals on its own: sealing only happens when the host dispatches `SealAuditChainMessage` or runs `nowo:audit-kit:seal`.
- Dev dependencies: phpstan/phpstan-phpunit 2.1.5, phpstan/phpstan-symfony 2.1.3. Demo lock: patch and minor updates within Symfony 8.1 (UiKit 2.79, doctrine/orm 3.8, doctrine/doctrine-bundle 3.4, twig 3.31.1); Symfony 8.2 is left for a later release.

[2.4.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v2.4.0

## [2.3.0] - 2026-11-29

### Added

- Tamper-evident hash chain over the action log (opt-in, `nowo_audit_kit.sealing`), see [SEALING.md](SEALING.md):
  - `nowo:audit-kit:seal` / `AuditSealerInterface`: seals unsealed rows in id order under one lock (Symfony Lock, configurable factory and key), batches of 500 in a transaction with a locking read that skips rows other transactions hold; never waits; rows dated in the future are sealed at once; `SealAuditChainMessage`.
  - Canonical form `v1` (`CanonicalForm`): `row_hash = SHA-256(prev_hash ‖ canonical entry)`, personal fields only through `pii_digest = HMAC-SHA-256(row_salt, fields)`, lossless JSON numbers; configurable plain / keys / personal properties per action log class (unknown names fail); actor and subject are personal by default (`ON DELETE SET NULL`).
  - Checkpoint and redaction **chain entries** (signed with the configured key, which is required in production; verification logs `audit.chain.unsigned` without one): a checkpoint names exactly the rows its delete pruned (`pruned_by`), a redaction exactly the rows it redacted (`redacted_by`); a mark excuses a row only when it points to an entry of the right kind inside the verified range.
  - `nowo:audit-kit:verify [--from] [--limit] [--anchor]` / `AuditChainVerifierInterface::verify()` and `verifyAnchor()`: keyset walk in constant memory from the latest checkpoint (or from genesis with `--from=1`), unsealed-row detection, anchor check (signature, head, hash, entry counts); exit 1 naming the first broken `chain_seq`; `VerificationResult` with `firstBroken {chainSeq, actionLogId, reason}`; `AuditChainVerifiedEvent`, `AuditChainBrokenEvent`; `VerifyAuditChainMessage`.
  - `AuditCheckpointWriterInterface::checkpoint($reason, $actor, $delete)`: the delete (with a lock keep-alive) and the entry under the seal lock, no entry when no sealed row was removed; `nowo:audit-kit:action-log:purge` uses it.
  - `AuditRedactorInterface::redact(list<int>)` / `redactInvolving($userId)`: drop the row salt and append a redaction entry, under the seal lock.
  - `AuditChainReaderInterface` (head, unsealed count, seal of a row, checkpoints, latest anchor) and `AuditChainAnchorInterface` / `nowo:audit-kit:anchor`: the current head with its entry counts, returned as data, logged as `audit.chain.head`, signed with HMAC-SHA-256 or Ed25519 (`AuditSealKeyProviderInterface`), `AuditChainAnchoredEvent`.
  - Tables `<prefix>seal`, `<prefix>anchor` (DBAL, added to the generated schema; `SealSchema`).
  - While sealing is off every port resolves to the no-op `NullAuditChain`.
- `KeysetDelete::run()` and `ActionLogRepository::purgeBefore()` take an optional callback run after every deleted batch.

### Changed

- `composer.lock` refreshed (development dependencies; no constraint changed).

### Documentation

- The correlation options that apply only with the bundle's provider (`inbound_headers`, `inbound_trusted_proxies_only`, `response_header_paths`, `messenger_child_ids`) are now marked as having no effect with a host provider, in USAGE and UPGRADING.

[2.3.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v2.3.0

## [2.2.0] - 2026-11-28

Additive minor over 2.1 (no BC break; everything new is opt-in). See [UPGRADING](UPGRADING.md#to-220).

### Added

- **Correlation id** on top of the new dependency `nowo-tech/correlation-contract` `^0.1`. The bundle consumes
  `CorrelationIdProviderInterface` as an optional port: by default the contract's `NullCorrelationIdProvider` (bound by
  `CorrelationProviderPass` only when nothing else binds the interface), or the host's own provider through an alias.
  `CorrelationContextProviderInterface` (optional) adds `caused_by`.
- **`correlation.provider: true`** (opt-in): the bundle's `Correlation\CorrelationIdHolder` (reset-safe stack,
  `kernel.reset`, bounded depth) with `CorrelationRequestSubscriber` (one id per main request; inbound ids are off by
  default, `inbound_headers` opts in to `X-Correlation-Id` / `traceparent` read from trusted proxies only, and the edge
  proxy must then strip or overwrite those headers; optional response header under
  `correlation.response_header_paths`, cleared at `kernel.terminate`) and `CorrelationConsoleSubscriber` (one id per
  command run).
- **Messenger** `Correlation\Messenger\CorrelationMiddleware` (service `nowo_audit_kit.correlation.messenger_middleware`,
  opt-in per bus): stamps `CorrelationIdStamp` on dispatch, restores the stamped id while a received message is handled
  (or, with `correlation.messenger_child_ids`, a new id with `caused_by` = the stamped one).
- **Monolog** `Correlation\Monolog\CorrelationLogProcessor` (`monolog.processor`, `correlation.monolog`): adds
  `extra.correlation_id` / `extra.caused_by`.
- **Outgoing HTTP** `Correlation\HttpClient\CorrelationHttpClient` (`correlation.http_client: true`): `http_client` sends
  the correlation header unless the caller set it.
- **Outgoing e-mail** `Correlation\Mailer\CorrelationMailerListener` (`correlation.mailer: true`, needs symfony/mailer):
  adds the correlation header to every e-mail sent inside a unit of work, unless already set.
- **`correlation.header_name`** (default `X-Correlation-Id`, validated as an HTTP token, e.g. `X-Request-Id`): the
  header of responses, outgoing requests and e-mails, so one id appears under the same name everywhere; the
  caller-set checks use it.
- **`correlation.inbound_headers`** defaults to `[]`: no inbound header is read, every request gets a new id, so a
  client-sent value never becomes the correlation id (keep it as an upstream id in your HTTP log). Opting in requires
  the edge proxy to strip or overwrite those headers.
- `CorrelationMiddlewareOrderPass` moves the correlation middleware in front of `dispatch_after_current_bus`, so
  messages dispatched with `DispatchAfterCurrentBusStamp` from a handler keep the received context and `caused_by`. A
  received stamp without a valid id counts as no stamp.
- `ChangeSetBuilder` makes values storable (invalid UTF-8 replaced, NaN / INF as `NaN` / `INF` / `-INF`), stores a
  `long_text` secret as a secret (no lengths), and its default secret pattern also covers `passphrase`, `pwd`, `auth`,
  `cookie`, `session`, `bearer`, `otp`, `salt`, `signature` and `cvv` (a generous heuristic; `public` opts a field out).
- `ActionLogTimelineSource` re-checks the correlation id of every row, and converts other sources' cursors to the
  server's timezone at whole seconds, so no row is skipped across sources.
- Messages without a parent stamp (a Scheduler tick, a message dispatched outside any unit of work) run under a fresh
  root id with `caused_by` null, with or without `messenger_child_ids`; `caused_by` is set only from a stamp. Messages
  dispatched outside any unit of work are not stamped.
- With a provider of the host's, the bundle registers no holder and no listener: the middleware only stamps on
  dispatch and steps aside on receive. `correlation.provider: true` together with a host binding of
  `CorrelationIdProviderInterface` fails the container build.
- **Traceability columns** (opt-in): `ActionLog\TraceableActionLogInterface` + `TraceableActionLogTrait`;
  `Doctrine\TraceableActionLogMetadataListener` maps nullable `correlation_id` (string 64, indexed), `caused_by`
  (string 64) and `changes` (json) on entities that implement the interface and do not map the fields themselves
  (attribute and XML mappings). The recorder fills `correlation_id` / `caused_by` on every row of such an entity, with no
  extra query.
- **Before → after changes**: `Change\ChangeSet` + `Change\ChangeSetBuilder` (configured by
  `action_log.changes.*`): allowlist policies `plain` / `public` / `secret` / `long_text`; secrets stored as
  `{changed: true}` only (configured `secret_fields` always; secret-looking names without a policy; nested keys masked);
  a secret-looking name declared `plain` throws `UnsafeTraceableFieldException` (no value in the message); strings over
  500 characters stored as lengths; sets over 16 KB (unescaped UTF-8 JSON) cut field by field. `ActionLogRecorder::record()`,
  `recordAndFlush()`, `recordIds()` and `recordIdsAndFlush()` take an optional trailing `?ChangeSet $changes`.
- **Reads**: `ActionLogCriteria(correlationId: ...)` (byte-for-byte match, also under case-insensitive collations;
  matches nothing on an entity without the column); `ActionLogView` gains `correlationId`, `causedBy`, `changes`.
- **Timeline contract**: `Timeline\TimelineSourceInterface` (tag `nowo_audit_kit.timeline_source`, autoconfigured),
  `TimelineEvent`, `TimelineSubject`, `TimelineCriteria`, keyset `TimelineCursor`, `TimelinePage`, `TimelineMerger`
  (stable merge of `limit + 1` per source) and `ActionLogTimelineSource` (subjects `user`, `scope`, `correlation`).
- Not in this release: the hash chain (sealing, checkpoints, verification, redaction). The schema leaves room for it
  (a later `redacted_at` column and separate seal / checkpoint tables), see [USAGE](USAGE.md#not-in-22-the-hash-chain).

### Changed

- PHP 8.6: `composer.json` allows PHP below 8.7 (was below 8.6). CI adds a forward-compatibility workflow with a
  PHP 8.6 cell and a Symfony 8.2 cell (stable Symfony 8.2.0).
- CI: new `release-gates` job in `.github/workflows/ci.yml` runs the `make release-check` gates (`rector-dry`, `validate-phpdoc`, `validate-translations`, `check-twig-extra`) on every full-mode push and PR, so they no longer fail only at release time. CI only, no bundle change.
- `ActionLogCriteria::scopeValue()` (private) is an instance method now (Rector `LocallyCalledStaticMethodToNonStaticRector`, needed for `make rector-dry` to pass). No behaviour change.

[2.2.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v2.2.0

## [2.1.0] - 2026-11-21

Additive minor over 2.0 (no BC break). See [UPGRADING](UPGRADING.md#to-210).

### Added

- **`ActionLog\ActionLogReaderInterface`**, a read port over the action log (REQ-ARCH-001 rule 1, DDD-host checklist
  B7): `pageByCriteria(ActionLogCriteria, ?ActionLogCursor)`, `countByCriteria()`, `latestEntries()` and
  `pageInvolving($userId, …)`. It returns `ActionLogView` snapshots (ids and scalars, never entities) in
  `ActionLogPage`s, newest first (`createdAt DESC, id DESC`), with keyset paging through `ActionLogCursor` (opaque
  URL-safe token: `toToken()` / `fromToken()`, `null` for a malformed token). Rows recorded while a caller pages never
  repeat or shift the rows already listed. Pages hold at most `ActionLogReaderInterface::MAX_LIMIT` (1000) rows. In id
  mode the actor / subject / involving filters match byte for byte (REQ-SEC-006), as `findByCriteria()` does, and the
  rows are read with array hydration, so nothing enters the entity manager (FrankenPHP worker, kernel reset off).
- `ActionLogRepository` implements the port, so a host repository that extends it can be type-hinted as the port.
- `ActionLog\ActionLogReader`, registered under `ActionLogReaderInterface` when `action_log.entity_class` is set: it
  uses the entity's repository when that extends `ActionLogRepository`, else a plain `ActionLogRepository`. Stateless
  (the repository is resolved on every call). A host no longer needs to extend the concrete repository to list rows.

### Fixed

- **The `scope` filter matches byte for byte (audit YC1-M1).** `scope` is the tenant / project key, but it was compared
  only by SQL `scope IN (...)` with the column collation: on MySQL / MariaDB `*_ci` collations (and PAD SPACE ones),
  `findByCriteria()`, `countByCriteria()` (1.x and 2.0 too) and the new `pageByCriteria()` / reader
  returned and counted the rows of `Tenant-A`, `TENANT-A`, `ténant-a` or `tenant-a ` for the scope `tenant-a`.
  Every read with a scope filter now re-checks each row with `===` against the filter scopes (keyset batches, as the
  id filters of 1.15.1 do), in relation and id mode, so look-alike rows are never returned, never counted and never
  take a slot in a page. PostgreSQL and SQLite compared exactly already. No schema change: the `scope` column keeps its
  collation (an optional binary collation only saves reads, see UPGRADING). A count with a scope filter now reads the
  id and scope of the SQL candidates instead of one `COUNT(*)`. `ActionLogCriteria` casts int and `Stringable` scopes
  (a Uuid) to string, so `scope: 5` or `scope: $uuid` still matches the stored `'5'` / UUID string as SQL `IN` did;
  the `$scope` parameter now also accepts `int` and `Stringable` (additive).

[2.1.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v2.1.0

## [2.0.0] - 2026-11-21

2.0.0 (REQ-ARCH-001 wave 1): removes only what 1.x announced (REQ-BC-001) and flips the two announced defaults. Read
[UPGRADING](UPGRADING.md#to-200) before updating: `composer require nowo-tech/audit-kit-bundle:^2.0 -W`.

### Changed

- **BREAKING: `action_log.flush_mode` defaults to `isolated`** (REQ-ARCH-001 rule 6; 1.18 notice and host-flush
  probe). `recordAndFlush()` / `recordIdsAndFlush()` write only the new row; the application's pending changes stay
  pending. A change that relied on the action log flush is no longer written, silently: see UPGRADING "A change that
  relied on the action log flush". An explicit `flush_mode: host` keeps the 1.x behaviour with no notice and no probe.
  `ActionLogRecorder::__construct()` keeps `host` as its own default for direct instantiation.
- **BREAKING: `attribute_opt_in` defaults to `true`** (announced in 1.13, 1.18 notice): `#[Auditable]` alone opts a
  class in. `attribute_opt_in: false` keeps ignoring it.
- **BREAKING: with `blame_mode: id`, a host override of `CurrentUserResolverInterface` / `BlameValueResolverInterface`
  fails the container build** while its twin (`CurrentActorProviderInterface` / `BlameIdResolverInterface`) keeps the
  bundle default (owner decision Q6; deprecated since 1.15). Aliases and services registered under the interface id
  count, including `#[AsAlias]` on autodiscovered classes; decorators (`#[AsDecorator]` included) count for
  `BlameValueResolverInterface` only, which 1.15–1.18 ignored silently in id mode. A decorator of
  `CurrentUserResolverInterface` stays allowed (the default actor provider reads it). The message names the services
  and the twin to alias. Reference mode is unchanged.
- Demo: runs in UiKit's demo platform shell (`nowo-tech/ui-kit-bundle` ^2.60); the demo's own masthead is gone and the pages use the shell page headers and section cards. Demo only, no bundle change.
- CI also runs on the `1.x` maintenance branch.

### Fixed

- **Isolated writes reference host entities by id.** A to-one association of the action log row (a host subclass's own
  `ManyToOne` / `OneToOne`, set by the subclass or by a host Doctrine listener on the shared event manager) that holds
  an entity of the application's entity manager is replaced by a reference of the bundle's entity manager. 1.15–1.18
  failed there with "A new entity was found through the relationship" in `flush_mode: isolated`; the host's instance
  is never written or detached. The reference uses the identifier of the application's unit of work, so targets whose
  identifier is an association work too. Refused with a `LogicException` before anything is flushed: a host entity
  persisted but not flushed yet; a row deleted after the host loaded it (the reference lookup of a target with
  subclasses finds nothing); and an association mapped with `cascade: ['persist']`, which in 1.15–1.18 isolated mode
  inserted the host's entity a second time and gave the host's instance the new row's id (with a pre-insert generator
  the identifier is restored before the exception). Tests: id-mode and relation-mode logs with a host listener,
  derived-identifier and single-table targets, IDENTITY and pre-insert generators, on SQLite and on MySQL 8.4,
  MariaDB 11.4 and PostgreSQL 16 (DBAL 4 and 3).

### Removed

- The 1.18 host-flush probe: the `nowo_audit_kit.host_flush_probe` service, `NowoAuditKitExtension::HOST_FLUSH_PROBE`,
  `ActionLog\ActionLogHostFlushProbeResetSubscriber` and the internal `HostFlushProbePass`. The trailing
  `?HostFlushProbe $hostFlushProbe` argument of `ActionLogRecorder::__construct()` stays, ignored, and with
  `ActionLogRecorder::BUNDLE_NAME` / `BUNDLE_NAMESPACE` is deprecated since 2.0 (removed in 3.0).
- The 1.18 default-flip notices: the internal `Deprecation\DefaultFlipNotices`, the
  `nowo_audit_kit.default_flip_notices` parameter and `NowoAuditKitBundle::boot()`.
- The 1.15 id-mode bridge of `BlamePortsPass` (host overrides of the 1.14 ports read in id mode) and its two notices.
- `ReferenceCollationListener::postGenerateSchemaTable()`, an internal no-op deprecated since 1.18.1. The
  `postGenerateSchema` path and its foreign-key regression tests (XI-6) stay.

### Security

- Supported versions: 2.x; 1.x receives security fixes rated Moderate and above for 6 months after 2.0.0 (backported
  to the last 1.x minor); Low ones are fixed in 2.x only.

[2.0.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v2.0.0

## [1.18.1] - 2026-11-21

### Fixed

- **Foreign keys of a host's id-mode action log kept in the generated schema (audit XI-6).** Since 1.15.1
  `ReferenceCollationListener` replaced the action log table on `postGenerateSchemaTable` (`setClassTable()`, DBAL 4.5+
  with ORM 3.7+); ORM 3.7–3.8 then added the table's foreign keys to the object it had replaced. On MySQL / MariaDB, a
  host subclass of `AbstractIdActionLog` that adds its own `ManyToOne` / `OneToOne` association therefore got no
  foreign key (and no index) for it from `doctrine:schema:update` / `doctrine:migrations:diff` (1.15.1–1.18.0). The
  bundle's own columns have no foreign keys; join tables of a `ManyToMany` were not affected. The listener now runs on
  `postGenerateSchema`, once every foreign key exists: with DBAL 4.5+ and ORM 3.7+ the table is rebuilt with its editor
  (foreign keys and indexes included) and swapped in with `GenerateSchemaEventArgs::setSchema()`; with anything older
  (ORM 2.x, ORM 3.0–3.6, DBAL 3.x–4.4) the column options are set in place. The platform is the one of the schema tool's
  entity manager, and a manager without an id-mode action log is left alone. Same collations as before.
  `postGenerateSchemaTable()` stays as a deprecated no-op; the `ManagerRegistry` constructor argument is unused
  (optional). To restore missing foreign keys see [UPGRADING](UPGRADING.md#to-1181). Tests: foreign keys and indexes
  with and without the listener for a host subclass with a ManyToOne, a OneToOne and a ManyToMany on MariaDB, MySQL 8.4,
  MySQL 5.7, PostgreSQL and SQLite platforms, and on real MySQL 8.4 / MariaDB 11.4 / PostgreSQL 16 (DBAL 4 and 3) with
  an `ON DELETE CASCADE` check.
- `ActionLogRecorder` reads the `scope` column length from the `FieldMapping` properties instead of its deprecated
  ArrayAccess (doctrine/orm#11211; ORM 2.20 field mappings, which are arrays, still work), so recording with
  `scope_context_key` raises no ORM deprecation. Test: no doctrine/orm#11211 deprecation while a fitting and a too long
  scope are recorded.

[1.18.1]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.18.1

## [1.18.0] - 2026-11-20

### Added

- **Host-flush probe (REQ-ARCH-001 rule 6 deprecation layer).** With an action log configured and
  `action_log.flush_mode` unset, `recordAndFlush()` / `recordIdsAndFlush()` run transaction-doctrine's
  `HostFlushProbe` on the entity manager of the action log class right before they flush it. Each entity class outside
  the bundle with pending changes (an action log row recorded earlier with `record()` and not flushed included; the new
  row never) triggers one `E_USER_DEPRECATED` per request, message or command: "Your pending changes to App\X were
  flushed by NowoAuditKitBundle; 2.0 no longer does." The probe only reads the unit of work; the flush is unchanged.
  It is reset at every boundary (`ActionLogHostFlushProbeResetSubscriber` and `kernel.reset`, worker mode with the
  kernel reset off included); transaction-doctrine's shared probe is used when its Symfony bundle is registered.
- `ActionLogRecorder::__construct()` takes an optional trailing `?HostFlushProbe $hostFlushProbe` (direct
  instantiation is unaffected).

### Deprecated

- Leaving `nowo_audit_kit.action_log.flush_mode` unset while an action log is configured: one notice per kernel boot.
  The default becomes `isolated` in 2.0. Set `flush_mode: isolated` to opt in now, or `flush_mode: host` to keep the
  current behaviour explicitly.
- Leaving `nowo_audit_kit.attribute_opt_in` unset while a profile is enabled: one notice per kernel boot. The default
  becomes `true` in 2.0 (announced in 1.13). Set `attribute_opt_in: true` to opt in now, or `false` explicitly.
- The id-mode legacy port overrides (`CurrentUserResolverInterface`, `BlameValueResolverInterface` with
  `blame_mode: id`) keep their 1.15 notices; 2.0 no longer reads them in id mode.

### Changed

- Requires `nowo-tech/transaction-doctrine` ^1.9 (the host-flush probe; 1.8.1 fixed GHSA-9wh3-m3m5-jffx and
  GHSA-65w2-9r4h-848g).

[1.18.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.18.0

## [1.17.0] - 2026-11-19

### Added

- Demo: `make test-e2e` and `make demo-screenshots` (root and `demo/symfony8`), two committed WebP screenshots in the README (REQ-DEMO-013).
- Concurrency (REQ-RUNTIME-003), documented in [CONCURRENCY.md](CONCURRENCY.md):
  - new runtime requirements `nowo-tech/transaction-contract` ^1.0 and `nowo-tech/transaction-doctrine` ^1.6;
  - `flush_mode: isolated` writes the row through transaction-doctrine's runner, which rolls the connection back to
    its entry level after a failure (savepoint-aware). Outside a transaction a deadlock or serialization failure is
    replayed at most twice (`ActionLogRecorder::MAX_ISOLATED_REPLAYS`) on a new entity manager; a lock conflict that
    remains is thrown as `ConcurrencyConflict` (`CONFLICT_001`); a `ConcurrencyConflict` thrown inside the write is
    rethrown unchanged (its `CONFLICT_002` is kept). Host Doctrine listeners run once per attempt: their side effects
    must be idempotent or happen after the commit;
  - `KeysetDelete::run()` (and so `ActionLogRepository::purgeBefore()` and the purge command) replays a deadlocked or
    serialization-failed batch at most twice outside a transaction (`KeysetDelete::MAX_BATCH_REPLAYS`), and throws
    `ConcurrencyConflict` for a conflict that remains, with `committed` set when earlier batches were deleted
    (`CONFLICT_002`);
  - `nowo:audit-kit:action-log:purge` prints `CONFLICT_001` / `CONFLICT_002` and exits with 75
    (`PurgeActionLogCommand::EXIT_CONFLICT`) on a lock conflict;
  - CI job "Databases": two-connection lock and race tests on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16, on DBAL 3
    and 4 (`tests/Database`, phpunit suite `Database`, `AUDIT_KIT_TEST_DATABASE_URL`);
  - CI job "Dependency floor (nowo-tech/transaction-* lowest, demo lock)" and `.scripts/check-demo-lock.py`.

### Changed

- A lock conflict of an isolated write, or of a keyset purge outside a transaction, is now thrown as
  `Nowo\TransactionDoctrine\WriteUnit\ConcurrencyConflict` (a `TransientStorageFailure`) with the DBAL error as
  previous, instead of the DBAL exception itself. See [UPGRADING.md](UPGRADING.md#to-1170).
- The demo lock installs the bundle's current requirements (`nowo-tech/migrations-kit-contracts`,
  `nowo-tech/transaction-*`).

### Fixed

- Demo e2e: the broken-avatar assertion accepts UiKit's avatar script dropping the failed picture.
- `record()`, `recordIds()` and the host-mode `*AndFlush()` methods no longer fail with "EntityManager is closed"
  after a failed flush of the host: a closed manager is replaced through the registry before the row is persisted
  (an open one is never cleared or reset), and actor / subject entities loaded by the closed manager are referenced
  through the new one by their identifier. The audit row of a failed action can now be written.
- A lock conflict met by the avatar resolver while the timeline renders is rethrown instead of being logged and
  swallowed (REQ-RUNTIME-003 rule 8).

[1.17.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.17.0

## [1.16.1] - 2026-11-16

### Fixed

- `ActionLogExactKeyColumns` no longer declares columns for the mapped superclass `abstract_id_action_log` (or any other mapped superclass / embeddable): it has no table, so MigrationsKit's `key_collation_check` reported a missing table. Only concrete entity tables are declared. No BC break; stateless, safe in FrankenPHP worker mode.

### Documentation

- Spec Kit baseline: the code inventory maps all 70 files under `src/` again (1.11 avatars, 1.14 id-mode action log, 1.15 blame ports, 1.15.1/1.16 key collation), with `FR-BLAME-001`, `FR-BLAME-ID-001`, `FR-ID-001`, `FR-KEY-001` and `FR-AVATAR-001` in the spec (REQ-SPECKIT-001/003).

[1.16.1]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.16.1

## [1.16.0] - 2026-11-13

### Added

- **`actor_id` / `subject_id` declared as identity keys for the REQ-SEC-006 gate.**
  `Collation\ActionLogExactKeyColumns` declares the two id-mode columns of every action log so
  `nowo:migrations:check-key-collations` asserts their binary NO PAD collation against the real schema — including a
  table created before 1.15.1, converted by hand, or restored from a dump, which `ReferenceCollationListener` cannot
  see. This bundle owns no table (`AbstractIdActionLog` is a mapped superclass), so the declaration is built from the
  **host's Doctrine mapping**: whatever the host called its log table and its two columns is what gets declared. In
  entity blame mode the actor and subject are relations, so nothing is declared. The contract comes from the
  dependency-free `nowo-tech/migrations-kit-contracts`; the service is tagged by autoconfiguration, and a host
  without MigrationsKitBundle simply never reads the tag.

[1.16.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.16.0

## [1.15.1] - 2026-11-13

Next patch: 1.15.1. REQ-SEC-006 (look-alike ids) for the id-mode action log. See
[UPGRADING](UPGRADING.md#unreleased).

### Security

- **Id-mode action log filters match ids byte for byte.** With an `AbstractIdActionLog` entity, the `actor`,
  `subject` and `involving` filters of `ActionLogRepository` (`findByCriteria()`, `countByCriteria()`,
  `findInvolving()`) compared `actor_id` / `subject_id` in SQL only. On the default MySQL / MariaDB collations
  `Bob`, `bób` and `bob ` matched `bob`, so a host listing one user's activity could also list a look-alike user's
  rows, and those rows could fill the page before the user's own.
  - SQL now only pre-selects. Every row is re-checked with `===` before the offset and the limit are applied, and
    the loop reads on until the page is full. `countByCriteria()` counts exact rows only.
  - A filter id that `ReferenceId` refuses matches nothing.
- **`ReferenceId` refuses unusable string ids** instead of storing them: leading or trailing whitespace (NBSP and
  other Unicode spaces included), control or format characters anywhere (newline, zero-width space, BOM, bidi
  marks), invalid UTF-8, more than 255 characters. They are never trimmed. Case, accents and normalisation forms stay
  significant.
  - `recordIds()` / `recordIdsAndFlush()` store such an id, or one longer than the mapped column, as `null` and log
    a warning (the id itself is not logged).
- **Binary NO PAD collation on `actor_id` / `subject_id`** of id-mode entities (new `ReferenceCollationListener`,
  applied to generated schemas on MySQL / MariaDB): `utf8mb4_nopad_bin` on MariaDB, `utf8mb4_0900_bin` on MySQL
  8.0.17+, `utf8mb4_bin` on older MySQL. When `doctrine.dbal.server_version` has no patch number (`8`, `8.0`) the
  listener falls back to `utf8mb4_bin` and logs a warning. Existing tables need the `ALTER` in UPGRADING.

### Changed

- Demo uses the UiKit base style (REQ-DEMO-014)

[1.15.1]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.15.1

## [1.15.0] - 2026-11-11

Next minor: 1.15.0. REQ-ARCH-001 rules 3 and 6: framework-free ports for `blame_mode: id` and an isolated action log
flush. Standard hosts need no change; nothing changes until a host opts in. See [UPGRADING](UPGRADING.md#unreleased).

### Added

- **Framework-free ports for `blame_mode: id`:**
  - `Security\CurrentActorProviderInterface::currentActor(): ?AuditActor` names who is acting by id and profile name.
    `AuditActor` is a new value object.
  - `Blame\BlameIdResolverInterface::resolveBlameId(ProfileSettings, ?AuditActor): ?string` gives the blame id.
  - Neither port uses a Symfony or Doctrine type, so a DDD host can implement them without Symfony Security.
  - The defaults (`SecurityCurrentActorProvider`, `ActorIdBlameIdResolver`) adapt the Symfony Security user. They
    write exactly what 1.14 wrote; equivalence tests compare them with the 1.14 algorithm.
  - In id mode the listener no longer needs `CurrentUserResolverInterface` or a Doctrine `ObjectManager` for blame.
  - On both blame paths `CurrentActorProviderInterface` now selects the profile, with the same result by default.
- **`action_log.flush_mode: isolated`** makes `recordAndFlush()` / `recordIdsAndFlush()` write only the new row:
  - It goes through a short-lived entity manager of the bundle (same connection, configuration and event manager),
    which is cleared and closed in the call.
  - The application's pending inserts and updates are neither flushed nor cleared.
  - The default, `host`, keeps the earlier behaviour (the whole entity manager is flushed).
  - Actor / subject must be managed and already flushed: a new, detached or persisted-but-unflushed user (also one
    with an assigned id) throws a `LogicException`.
  - On DBAL 3 enable savepoints (`use_savepoints: true`): without them a failed isolated write inside a host
    transaction marks it rollback-only.
  - REQ-ARCH-001 rule 6 is therefore opt-in in 1.x; switching the default to `isolated` in 2.0 is planned, pending
    the owner's decision.
- `AuditableEntityListener` accepts `?CurrentUserResolverInterface` (null when an actor provider is given) and the new
  optional `$currentActorProvider` / `$blameIdResolver` arguments.

### Deprecated

- With `blame_mode: id`, aliasing `CurrentUserResolverInterface` or `BlameValueResolverInterface` to your own service
  is deprecated. Alias `CurrentActorProviderInterface` / `BlameIdResolverInterface` instead.
  - The override keeps working in 1.x.
  - A deprecation is triggered when the container is built.
  - 2.0 no longer reads these ports in id mode.

### Tests

- `AuditableEntityListenerIdPortsTest` compares the 1.15 id ports with the 1.14 algorithm, user by user:
  - users: guest, no `getId()`, UUID, int, unusable id, a profile without blame;
  - the same profile, blame and timestamps for each;
  - 700 alternating writes on one kept-alive listener.
- `ActionLogFlushIsolationTest` (rule 6):
  - `host` mode still flushes pending host changes;
  - `isolated` mode leaves a pending insert and a pending update unflushed, keeps the identity map and keeps the
    entity manager open;
  - the row follows a host transaction rollback;
  - unflushed (also with an assigned id), detached or wrong-class users throw;
  - 550 isolated writes keep the unit of work and memory flat.
- `DddPortsHostIntegrationTest` (`DddPortsTestKernel`) is a strict DDD host:
  - no Symfony Security, so the security adapters are removed from the container;
  - a dedicated `domain` entity manager on its own connection, with XML mapping and ids only;
  - the host's `CurrentActorProviderInterface` is its only adapter;
  - profile selection by actor;
  - 200 alternating actors on one kernel;
  - the isolated action log on the dedicated manager.
- `BlamePortsPassTest`: BC fallback and deprecations.

### Documentation

- USAGE has "Standard host", "DDD host" and "Action log flush mode" sections, the framework-free ports and an adapter
  example. CONFIGURATION documents `action_log.flush_mode`. The FrankenPHP worker audit is updated.

[1.15.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.15.0

## [1.14.1] - 2026-11-11

Next patch: 1.14.1.

### Security

- **Timeline avatar memo kept across requests and messages (REQ-RUNTIME-002, Low):** `ActionLogAvatars`, the
  per-user memo behind `nowo_audit_kit_avatar_url()` / `nowo_audit_kit_prime_avatars()`, was emptied only by
  `kernel.reset`. With the kernel kept alive and no services resetter (FrankenPHP worker mode with kernel reset false,
  Messenger consumers), a user's avatar URL stayed for the life of the worker: a changed or removed picture was still
  shown, a multi-tenant host whose tenants share user ids could show tenant A's picture URL for tenant B's user, and
  the memo grew with every user seen. The new `ActionLogAvatarsResetSubscriber` (registered by the bundle) empties it at
  the start (`kernel.request`) and end (`kernel.finish_request`) of every main request, at
  `WorkerMessageReceivedEvent` / `WorkerMessageHandledEvent` / `WorkerMessageFailedEvent` (event names as strings,
  Messenger stays optional) and at `console.terminate`. Within one unit of work the memo now holds at most
  `ActionLogAvatars::MAX_MEMOISED` (1,000) users, and it is keyed by user class + id (one resolver call per user
  class; Doctrine proxies map to their entity class), so two user classes with the same id never share a picture.
  The bundle cannot see tenants: one unit of work that renders timelines for several tenants whose users share ids
  (a digest loop, for example) must call `ActionLogAvatars::reset()` between tenants. Affected: **1.11.0 to 1.14.0** (hosts that render the timeline
  avatars, i.e. bind `ActionLogAvatarResolverInterface`; the default null resolver memoises only nulls).

### Tests

- `tests/Integration/ActionLogAvatarsWorkerTest.php`: one kernel, no services resetter, 1,000 HTTP requests and 1,000
  Messenger messages (one in five failing) for two tenants whose users share ids, rendering
  `nowo_audit_kit_avatar_url()`; each unit gets its own tenant's URL, the memo is empty after every boundary (also
  `console.terminate`), memory margin 1 MiB. Unit tests for the subscriber, `reset()` and the bound.
- `symfony/messenger` added to `require-dev` (tests only).

### Documentation

- `docs/FRANKENPHP-WORKER-AUDIT.md` refreshed for 1.14.1 (was at 1.1.16): avatar memo (W-04), boundary events,
  worker tests. USAGE: the memo lifetime.

[1.14.1]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.14.1

## [1.14.0] - 2026-11-11

DDD host path: user ids instead of entity relations (blame_mode: id) and XML mapping; an object's __toString() is never stored as a user id. See [UPGRADING](https://github.com/nowo-tech/AuditKitBundle/blob/v1.14.0/docs/UPGRADING.md#to-1140).

### Added

- `blame_mode` (`reference` default | `id`): with `id` the blame fields receive the current security user's `getId()`
  as a string (`UserIdBlameValueResolver`), never the user identifier, so XML-mapped domains can keep plain id
  columns. `user_class` becomes optional in that mode and may be an interface.
- `AbstractIdActionLog`: action log mapped superclass with `actor_id` / `subject_id` id columns (string 64, no foreign
  key, no user entity), and `ActionLogIdRecorderInterface::recordIds()` / `recordIdsAndFlush()` (implemented by
  `ActionLogRecorder`; on `AbstractActionLog` the ids become Doctrine references).
- `ActionLogEntryInterface`, implemented by both superclasses; `AbstractActionLog::getActorId()` / `getSubjectId()`.
- XML mapping of both superclasses (`src/Resources/config/doctrine/action_log/*.orm.xml`) and
  `action_log.mapping: attribute|xml` to register it instead of the attributes.
- `Nowo\AuditKitBundle\Model\ReferenceId` (id normalisation shared by the recorder and the repository).
- Trait docblocks and USAGE list the XML fields to map for `TimestampableTrait`, `BlameableTrait`,
  `CreatedAtImmutableTrait` and `PublicUuidTrait`.
- Kernel test of a DDD host: XML-mapped domain without attributes, `blame_mode: id` without `user_class`, id-mode
  action log on the shipped XML; a test checks the XML mapping equals the attributes.

### Changed

- `ReferenceId` (used by `AbstractIdActionLog::setActorId()` / `setSubjectId()`, `recordIds()` and the repository
  filters) only stores explicit ids: scalars, Symfony `Uuid` / `Ulid`, or what `getId()` returns. An object's own
  `__toString()` is never used, so a security user without `getId()` (e.g. `InMemoryUser`, whose string form is the
  identifier / e-mail address) is "no user" (audit LQ-A-L1). `blame_mode: id` reads the user through the same object
  path, so a `getId()` that returns a `Stringable` id value object (DDD `UserId`) is blamed (audit LQ-A-D-L1).
- CI runs `composer igor` (FrankenPHP worker-state audit) as its own job.
- `user_class` is no longer required for a profile with `blameable: false` (it then matches every security user).
- `ActionLogRepository` accepts `AbstractIdActionLog` entities (filters compare the stored ids; no join) and the
  timeline partial prints the stored ids for them. `resolve_target_entities` is not prepended for an interface
  `user_class`.

[1.14.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.14.0

## [1.13.0] - 2026-11-10

Target **1.13.0**: opt-in without bundle types (DDD audit 2026-11-09, gap G3). Additive; see [UPGRADING](UPGRADING.md#to-1130).

### Added

- **`nowo_audit_kit.auditable_entities`** (list, default `[]`): classes audited without any AuditKit interface or
  trait. An entry may be the entity class, a parent class or an interface of your own (a marker of your persistence
  layer), so the domain class never imports a bundle type. Each entry must exist (checked when the container is
  built). Only the configured `fields.*` that exist and accept the value are written; any other is skipped and a
  warning is logged once per class and field (audit KO-A-L1), so a class with only `createdAt` never fails a flush.
- **`nowo_audit_kit.attribute_opt_in`** (bool, default `false`): with `true`, `#[Auditable]` alone (no interface or
  trait) opts a class in, with the same guarded writes. The default keeps the 1.12 behaviour (the attribute alone is
  ignored); it becomes `true` in 2.0 (audit KO-A-M1).

### Changed

- **`#[Auditable]` is read on the class and its parent classes** (audit KO-A-L2), so `#[Auditable(enabled: false)]` on
  an entity also applies to its subclasses and to its Doctrine proxies (legacy proxies extend the entity). It always
  opts out, also over `auditable_entities`. Before, an opted-out class loaded as a proxy was audited on update.
- The audit decision is memoised per class (one reflection per class instead of one per persisted entity, KO-A-I1).
  Classes using the interfaces or traits are otherwise written as before.

[1.13.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.13.0

## [1.12.0] - 2026-11-09

Target **1.12.0**: ports for hexagonal hosts (DDD adapter audit 2026-11-09, gaps G1, G2, G5). Additive; the defaults keep
the previous behaviour.

### Added

- **`Nowo\AuditKitBundle\Security\CurrentUserResolverInterface`** (`resolve(): ?UserInterface`), implemented by
  `CurrentUserResolver` and aliased to it. `AuditableEntityListener` now type-hints the interface, so the actor can
  come from somewhere else than the token storage (Messenger, impersonation, CLI).
- **`Nowo\AuditKitBundle\Blame\BlameValueResolverInterface`** (`resolve(ProfileSettings, ObjectManager): mixed`): the
  value written into the blame fields. Default **`EntityReferenceBlameValueResolver`** (the previous code, moved
  unchanged out of the listener). Opt-in **`SecurityUserIdBlameValueResolver`** blames a firewall user that is not the
  `user_class` entity through `getReference($userClass, $user->getId())`, instead of leaving blame `null`. It refuses
  `null`, `''`, `'0'`, zero and negative ids, passes id objects (Uuid / Ulid) through, and takes an optional
  `$acceptedUserClasses` list to trust only the wrapper classes that carry the `user_class` id (audit JV-A1..A3).
- **`Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface`** (`record()`, `recordAndFlush()`), implemented by
  `ActionLogRecorder` and aliased to it when the action log is enabled.

### Changed

- `AuditableEntityListener` takes an optional last argument `?BlameValueResolverInterface $blameValueResolver` (null
  builds the default); `AuditablePropertyResolver::setBlame()` accepts `mixed` (was `?object`) so a host resolver
  can write a scalar id into its own fields. `BlameableInterface` / `BlameableTrait` are unchanged.

- Docs: new USAGE section "Using it from a DDD / hexagonal application" (where the bundle sits in a hexagonal host, the ports, events and DTOs to build an anti-corruption layer on, and the known limitations).

[1.12.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.12.0

## [1.11.0] - 2026-11-04

Target **1.11.0**: actor and subject avatars in the action log timeline (avatar contract v1.1, §10.4).

### Added

- **`Nowo\AuditKitBundle\Avatar\ActionLogAvatarResolverInterface`** (`urlFor(object $user, int $size)` /
  `urlsFor(list<object> $users, int $size)`, keyed by `AuditAvatarKey::of($user)`, the user's id as a string), with
  the default **`NullActionLogAvatarResolver`** wired by an alias: with it nothing changes. The application overrides
  the alias to show pictures.
- Timeline avatars: `_timeline.html.twig` calls **`nowo_audit_kit_prime_avatars(entries)`** at its top (one
  `urlsFor()` call per include, size 24, memoised per request and reset by `kernel.reset`), then shows a 24 px
  decorative avatar before the actor's and the subject's name when the resolver returned a URL. A deleted actor
  ("by system"), a user without an id and an account the resolver answers null for (anonymised, erased) get no
  avatar. **`nowo_audit_kit_avatar_url(user)`** returns the memoised URL for hosts that draw their own.
- **`Avatar\AvatarUrlPolicy`** (a copy of UiKit's, AuditKit only suggests UiKit): only `https://` URLs without
  userinfo and same-origin `/` paths reach `<img src>`; `http:`, `data:` (including `data:image/…`), `javascript:`,
  `blob:`, `//host`, IPv6-literal hosts, ports above 65535, backslashes, quotes, `<`, `>`, backtick, control
  characters (also a trailing line feed) and anything over 2048 bytes are dropped (UiKit's case table,
  `tests/Fixtures/avatar/url-policy-cases.json`). The avatar markup prints the URL as a string, so autoescape always
  applies. A throwing resolver
  gives no pictures and a warning; a rejected URL logs a debug line with the user key, never the URL.
- `action_log/_avatar.html.twig`: the same markup and classes as UiKit's `partials/_avatar.html.twig`
  (`nowo-ui-avatar nowo-ui-avatar--sm has-image`, `img.nowo-ui-avatar__image[data-nowo-avatar-image]`, `alt=""`,
  `width` / `height` 24, `loading="lazy"`, `decoding="async"`, `referrerpolicy="same-origin"`, no inline style or
  handler). With UiKit ≥ 2.26 installed it is styled and gets the broken-picture fallback of `nowo-ui-avatar.js`.
- Demo: `/timeline` with a demo resolver (a picture, a broken URL, an anonymised account, a rejected `http:` URL) and
  a Playwright + axe e2e suite (`demo/symfony8/e2e`).

[1.11.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.11.0

## [1.10.0] - 2026-10-27

@NowoAuditKitBundle Twig namespace via TwigPathsPass with app override path (REQ-TWIG-001/002); @NowoAuditKit deprecated See [UPGRADING](UPGRADING.md#to-1100).

### Added

- **Twig namespace (REQ-TWIG-001, REQ-TWIG-002):** new `TwigPathsPass` registers the bundle views under `@NowoAuditKitBundle` on the native Twig loader — `prependPath()` for `templates/bundles/NowoAuditKitBundle/` when it exists, then `addPath()` for `src/Resources/views` — so application overrides always win. The timeline partial is now documented as `@NowoAuditKitBundle/action_log/_timeline.html.twig`; USAGE gains an "Overriding templates" section (subpath table, freeze rule, procedure, recovery). Covered by `TwigPathsPassTest` and a TwigBundle kernel test.

### Deprecated

- The `@NowoAuditKit/...` Twig namespace (Symfony's automatic bundle namespace) still resolves the same templates, but is deprecated in favour of `@NowoAuditKitBundle/...`. See [UPGRADING](UPGRADING.md#unreleased).

[1.10.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.10.0

## [1.9.0] - 2026-10-25

twig/extra-bundle and twig/string-extra are now required (REQ-TWIG-004). See [UPGRADING](UPGRADING.md#to-190).

### Changed

- **Dependencies (REQ-TWIG-004):** `twig/extra-bundle` `^3.12` and `twig/string-extra` `^3.12` are now required, because the bundle ships the `@NowoAuditKit/action_log/_timeline.html.twig` partial. They bring in `symfony/twig-bundle` and `twig/twig`, so `symfony/twig-bundle` is no longer listed under `suggest`. `make check-twig-extra` (and so `make release-check`) now passes.

- **Developer tooling (REQ-MAKE-002):** `make release-check` runs the full REQ-MAKE-002 chain in order (ensure-up, co-author and open-PR gates, check-twig-extra, check-no-raw-html-form, validate-translations, composer-sync, cs-fix, cs-check, rector-dry, phpstan, igor, test-coverage, demo release-check). New `make check-twig-extra` (`.scripts/check-twig-extra.sh`, REQ-TWIG-004) and `make check-no-raw-html-form` (`.scripts/check-no-raw-html-form.sh`, REQ-TWIG-005) targets.

[1.9.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.9.0

## [1.8.0] - 2026-10-20

Timeline translations for it/fr/pt/de/nl, translation key-parity gate, clock-driven purge cutoff, dependency refresh and REQ tooling fixes. See [UPGRADING](UPGRADING.md#to-180).

### Added

- Action-log timeline translations for Italian, French, Portuguese, German and Dutch (`NowoAuditKitBundle.{it,fr,pt,de,nl}.yaml`, REQ-I18N-002).
- `make validate-translations` (`.scripts/validate-translations.php`): catalogue key parity against `en`, wired into `release-check` (REQ-MAKE-004).

### Changed

- `nowo:audit-kit:action-log:purge` computes its cutoff from the injected PSR-20 clock (`Psr\Clock\ClockInterface`, optional constructor argument) instead of `new DateTimeImmutable()` (REQ-DI-001).
- `.github/SECURITY.md` follows the canonical Nowo policy template (REQ-SEC-003).
- Tooling: Rector PHP set matches the PHP 8.2 floor (`php82`; six final classes become `readonly` classes, no behaviour change); `make help` follows the standard block order; the co-author check accepts git worktrees.
- Dependencies refreshed (Composer and pnpm/npm lock files of the bundle and its demos, campaign 2026-10-19).
- `.php-cs-fixer.dist.php`: `new ParallelConfig(2)` (REQ-CS-001).
- Documentation: wave-1 REQ compliance — README documentation list order, canonical issue templates, CONTRIBUTING Code of Conduct link and Cursor Agent settings (REQ-IDE-006), tables of contents in long docs, demo compose project name `audit-kit-bundle-demo-symfony-8`, Spec Kit inventory refresh (41/41 after the new catalogues).

### Fixed

- Demo entrypoint copied `/app/Caddyfile(.dev)` to `/etc/caddy/Caddyfile`, a path `frankenphp run --config /etc/frankenphp/Caddyfile` never reads; it now overrides `/etc/frankenphp/Caddyfile` (REQ-DEMO-010).

[1.8.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.8.0

## [1.7.0] - 2026-10-16

### Added

- **`Doctrine\SqlFulltext`** (final, static) — DQL text search: `clause(array $fields, string $query, string $param, bool|Connection|AbstractPlatform $mysql, int $minTokenLength = 3, ?array $stopwords = null): array{string, array<string, string>}` returns `MATCH(f1, f2) AGAINST(:param BOOLEAN) > 0` with a boolean prefix query on MySQL / MariaDB, or `(f1 LIKE :param ESCAPE '\' OR …)` with `SqlLike::contains()` on other platforms and when no usable word remains. `booleanQuery()` splits like the InnoDB FULLTEXT parser, drops short words (`DEFAULT_MIN_TOKEN_LENGTH = 3`) and stopwords (`INNODB_STOPWORDS`), dedupes and returns `+word*` terms; `snippet(string $text, string $query, int $width = 90)` returns the text around the first matching word with `…` cuts; `isMysql()` detects the platform from a `Connection` / `AbstractPlatform`. The `MATCH` DQL function (e.g. `beberlei/doctrineextensions` `MatchAgainst`) is registered by the host; the bundle does not depend on it.
- Spec [`005-sql-fulltext`](../specs/005-sql-fulltext/spec.md) (extracted from Symfony Beacon spec 151 `PaletteTextMatch`).

[1.7.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.7.0

## [1.6.0] - 2026-10-14

### Added

- **`Doctrine\KeysetDelete::run(Connection $connection, string $table, string $where, array $params = [], array $types = [], int $batchSize = 1000, string $idColumn = 'id'): int`** — deletes the rows matching a `WHERE` clause in short primary-key batches on DBAL: `SELECT id … ORDER BY id` with the platform limit and a keyset bound (`id > last id`), then `DELETE … WHERE id IN (…)`, until a short batch. Positional or named placeholders, array parameters, empty clause (every row), integer or string primary keys. Reserved named parameter `keysetDeleteAfterId`.
- Spec [`004-keyset-delete`](../specs/004-keyset-delete/spec.md) (Beacon `KIT-EXTRACTION.md` row #21).

### Changed

- `ActionLogRepository::purgeBefore()` delegates to `KeysetDelete` (same results; the first batch no longer carries `id > 0`). `ActionLogRepository::DEFAULT_BATCH_SIZE` is still 1000.

[1.6.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.6.0

## [1.5.0] - 2026-10-13

### Added

- **Action log (opt-in, `nowo_audit_kit.action_log.entity_class`):** append-only *who did what, to whom* log, independent of the entity-level audit fields.
  - `ActionLog\AbstractActionLog` mapped superclass: `action` (string 48), `actor` / `subject` (`ManyToOne` to the default profile `user_class`, `ON DELETE SET NULL`), `context` (json), `scope` (string 64, nullable), `ip_address` (45), `created_at` (`CreatedAtImmutableTrait`). Explicit column names; hosts declare table, indexes and repository and may rename columns with attribute / association overrides (existing tables map with no migration).
  - `ActionLog\ActionLogRecorder`: `record()` / `recordAndFlush()` with `string|BackedEnum` actions, client IP from `RequestStack`, optional `scope_context_key`.
  - `ActionLog\ActionLogRepository` + `ActionLogCriteria`: filters by actor, subject, actor-or-subject, scope(s), action(s), date range, limit / offset; `countByCriteria()`, `findLatest()`, `findInvolving()`; keyset `purgeBefore()` in batches.
  - `nowo:audit-kit:action-log:purge --older-than-days=N [--action=…] [--all-actions] [--batch-size=N]` with a configurable default action list (`purge.actions`).
  - Optional Twig partial `@NowoAuditKit/action_log/_timeline.html.twig` (UiKit `nowo-ui-*` classes, overridable translation keys; `NowoAuditKitBundle` translations en / es).
  - Configuration `action_log.{entity_class, register_mapping, scope_context_key, capture_ip, purge.{older_than_days, batch_size, actions}}`; the bundle prepends the Doctrine mapping of the superclass when enabled.
- Spec [`003-action-log`](../specs/003-action-log/spec.md) (Beacon spec 138 FR-040), including a schema-diff test against a copy of Beacon's `user_action` mapping (SQLite and MySQL 8).

### Dependencies

- `symfony/console` `^7.4 || ^8.0` is now required (purge command). `twig/twig` added as a dev requirement; `symfony/twig-bundle` and `nowo-tech/ui-kit-bundle` are suggested.

[1.5.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.5.0

## [1.4.0] - 2026-10-13

### Added

- **Public UUID:** `Model\PublicUuidInterface` + `Model\PublicUuidTrait` (`uuid` string column, length 36, not null; `getUuid()`, `assignUuid()` — trims, empty is a no-op, non-RFC value throws `InvalidArgumentException('invalid_uuid:<value>')` — and `ensureUuid()`, UUID v7 when empty). `Doctrine\PublicUuidListener` (global `prePersist`, registered by the bundle) fills it for entities implementing the interface only.
- **`Model\CreatedAtImmutableTrait`:** non-null, append-only `createdAt` (`datetime_immutable`) set by `initializeCreatedAt()`; the alternative to `TimestampableTrait` for rows that are never updated.
- **`Doctrine\SqlLike`:** `escape()`, `contains()` and `ESCAPE_CLAUSE` (`ESCAPE '\'`) so `LIKE` searches match `%`, `_` and `\` literally on MySQL and SQLite.
- Spec [`002-doctrine-helpers`](../specs/002-doctrine-helpers/spec.md).

### Dependencies

- `symfony/uid` `^7.4 || ^8.0` is now required.

[1.4.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.4.0

## [1.3.0] - 2026-10-13

### Fixed

- **`default_profile` across configuration files:** the default profile is now resolved after all configuration files are merged. Previously each file filled `default_profile` with its own first profile, so a later file (e.g. `when@prod`) that only declared or tweaked `profiles` silently overrode an explicit `default_profile` from another file.

### Changed

- **Requirements:** Symfony floor raised from `^7.0` to `^7.4` (still `|| ^8.0`), matching what CI actually installs; the `7.0` CI matrix cell was removed.

[1.3.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.3.0

## [1.2.0] - 2026-10-13

### Fixed

- **Audit fields were never written in real applications**: the listener was tagged `doctrine.orm.entity_listener` without `entity`, which DoctrineBundle never attaches, so it only ran on entities mapping `#[ORM\EntityListeners]`. A global Doctrine listener (`AuditableDoctrineListener`, `prePersist` / `preUpdate`) now audits every auditable entity; entities that still map `AuditableEntityListener` explicitly are audited once, as before.
- **`BlameableTrait` was unmappable** (`#[ORM\ManyToOne]` without `targetEntity` on an `?object` property). It now targets the new `Model\AuditUserInterface`, which the bundle maps to the default profile `user_class` (or the AuthKit `user_class` fallback) via `doctrine.orm.resolve_target_entities`.

[1.2.0]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.2.0

## [1.1.19] - 2026-10-13

### Changed

- Development: `composer.json` pins `config.platform.php` to 8.2.0 so the committed lock stays installable on the minimum PHP; CI overrides the platform per matrix cell.

### Dependencies

- `doctrine/orm` 3.7.4 → 3.7.5 (development lock; #23).

[1.1.19]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.1.19

## [1.1.18] - 2026-10-09

### Dependencies

- **Dev tooling:** `igor-php/igor-php` constraint raised to `^0.10.0` (Dependabot); `phpstan/phpstan` 2.3.1, `phpstan/phpstan-phpunit` 2.1.1, `phpstan/phpstan-symfony` 2.1.0, `rector/rector` 2.7.0, `nowo-tech/phpstan-frankenphp` 1.2.3.
- **Demo:** Symfony 8.1.8, `doctrine/orm` 3.7.4, `doctrine/dbal` 4.5.0, `twig/twig` 3.30.0; regenerated `config/reference.php`.
- PHP CS Fixer bot passes (no functional change).

[1.1.18]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.1.18

## [1.1.17] - 2026-09-27

### Added

- **REQ-CS-008:** `igor-php/igor-php` (require-dev only), root `igor.json`, Composer/`Makefile` `igor` target, and `release-check` wiring for FrankenPHP worker-state audit.

### Changed

- **Worker safety (Igor):** justified `// @igor-ignore` annotations and/or `ResetInterface` / request-scoped fixes so `make igor` passes on package `src/`.

[1.1.17]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.1.17

## [1.1.16] - 2026-09-24

### Fixed

- **FrankenPHP worker mode without kernel reset:** `CurrentUserResolver` no longer attributes `created_by` / `updated_by` (or picks the profile) from a token left over from a previous request. During an HTTP request it only trusts the token when the main request passed a firewall with security enabled (`_firewall_context` + `security.firewall.map`); CLI and Messenger (no main request) keep using the token set by the caller. New optional constructor arguments `$requestStack` and `$firewallMap` (autowired). See [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md).
- **Blame `getReference`:** uses the Doctrine event's `ObjectManager` when it is an `EntityManagerInterface` (safer under multi-EM apps and worker scenario B); injected EM kept as fallback (BC).
- Runtime dependency declared: `symfony/http-foundation` (used by `CurrentUserResolver` / `RequestStack`).

### Changed

- Worker-mode audit document: [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md) (scenario B: kernel not reset between requests).
- README FrankenPHP claim links to the worker audit.
- Spec Kit baseline: FR-ORM-006, FR-SEC-003; inventory last audited **2026-09-24**.

## [1.1.15] - 2026-08-24

### Changed

- **Demos:** MySQL env policy in FrankenPHP stack (REQ-DEMO-011).
- **Docs:** PHP-FIG PSR evaluation (REQ-CS-007).
- **Style:** PHP CS Fixer alignment.

### Notes

- **No API or configuration changes** for integrators unless noted above.

[1.1.15]: https://github.com/nowo-tech/AuditKitBundle/releases/tag/v1.1.15

## [1.1.14] - 2026-08-19

### Changed

- **Maintainer:** refresh `composer.lock` after PHP CS Fixer CI run.

## [1.1.13] - 2026-08-19

### Security

- **CI:** run `composer audit --locked` after dependency install (REQ-SEC / P3).

## [1.1.12] - 2026-08-18

### Changed

- **Demos:** pin `nowo-tech/hot-reload-bundle` to `^1.4` with FrankenPHP Mercure/`hot_reload` (`dev`/`test` only).

## [1.1.11] - 2026-07-29

### Fixed

- Makefile Compose detection: explicit empty-`DOCKER_BIN` fallback to `docker-compose`; keep absolute `docker` path so a local `docker/` directory cannot shadow the CLI under GNU make (REQ-MAKE-010).

## [1.1.10] - 2026-07-29

### Changed

- Root and demo Makefiles prefer Compose V2 (`docker compose`) and fall back to `docker-compose` V1 (REQ-MAKE-010).

## [1.1.9] - 2026-07-28

### Fixed

- `make demo-smoke`: boot with `FRANKENPHP_MODE=classic`, wait for container readiness, retry HTTP 200 (REQ-TEST-011).

## [1.1.8] - 2026-07-28

### Fixed

- Demo Makefile: fall back to `docker compose` when `docker-compose` is missing (GitHub Actions / Compose V2) (REQ-TEST-011).

## [1.1.7] - 2026-07-28

### Fixed

- Demo Makefiles: optional `-include` of monorepo `Makefile.demo-*.mk` helpers so `make demo-smoke` works on GitHub Actions (REQ-TEST-011).

## [1.1.6] - 2026-07-28

### Fixed

- Makefile: optional `-include` of monorepo `Makefile.update-deps.mk` so `make demo-smoke` works on GitHub Actions (REQ-TEST-011).

## [1.1.5] - 2026-07-28

### Added

- **`LoggerInterface`** on `AuditableEntityListener` (default `NullLogger`); warning log when blame Doctrine reference fails (REQ-OBS-001).
- Runtime dependency `psr/log` (^1 || ^2 || ^3).
- **`make demo-smoke`** + `.github/workflows/demo-smoke.yml` (REQ-TEST-011).
- **`make check-open-prs`** / `.scripts/check-open-prs.sh` wired into `release-check` (REQ-REL-003).

### Changed

- Demo FrankenPHP image: `dunglas/frankenphp:1-php8.5-alpine` (REQ-DEMO-010).
- Spec Kit baseline inventory: `Profile/*` mapped; last audited **2026-07-28** (REQ-SPECKIT-001 / REQ-SPECKIT-003).
- Long docs: Table of contents (REQ-DOCS-005).
- `docs/SECURITY.md`: Attack surface, threat model, mitigations, logging (REQ-SEC-001).

## [1.1.4] - 2026-07-27

### Added

- **`Psr\Clock\ClockInterface`** injected into `AuditableEntityListener` (REQ-DI-001); timestamps use the clock instead of `new DateTimeImmutable()` / `new DateTime()`.
- Runtime dependency `psr/clock` (^1.0); `symfony/clock` in require-dev for tests.
- **REQ-SF-005**: `SYMFONY_DEPRECATIONS_HELPER=max[direct]=0` in `phpunit.xml.dist`.
- **REQ-SEC-004**: AI security audit grade **Pass (good)** / risk **Low** recorded in `docs/SECURITY.md`.

### Changed

- Timestamp creation is clock-driven (same “now” semantics under the default Symfony clock; tests can freeze time via `MockClock`).
- Dev tooling lockfile: `friendsofphp/php-cs-fixer` → v3.95.17, `phpstan/phpstan` → 2.2.6, `rector/rector` → 2.5.8.

## [1.1.3] - 2026-07-23

### Added

- **REQ-CS-005**: `nowo-tech/phpstan-frankenphp` (require-dev) with `ruleset-classic` + `ruleset-worker` in `phpstan.neon.dist`.
- **REQ-DOCS-017**: FrankenPHP Friendly Worker Mode banner (`docs/images/frankenphp-friendly.png`) and canonical claim in README.
- Root Makefile `down-dev` alias (REQ-MAKE-007); demo aggregator `update-bundle` target (REQ-MAKE-003).

### Changed

- PHP-CS-Fixer `fully_qualified_strict_types.import_symbols` enabled; source/tests use imported symbols instead of leading-backslash FQCNs (no runtime behavior change).
- `docs/CONTRIBUTING.md` notes FrankenPHP PHPStan rulesets in the PR checklist.

## [1.1.2] - 2026-07-22

### Added

- Demo `symfony8`: `FRANKENPHP_MODE` (`classic` \| `worker`, default `worker`) via `.env` / Compose, with dedicated `docker/entrypoint.sh` (REQ-DEMO-010).

### Changed

- Demo FrankenPHP entrypoint no longer switches Caddyfile from `APP_ENV`; mode is controlled only by `FRANKENPHP_MODE`.
- `docs/DEMO-FRANKENPHP.md` documents classic vs worker switching.
- CI: `actions/checkout` bumped from v6 to v7.

## [1.1.1] - 2026-07-16

### Added

- **REQ-GIT-001**: CI job `git-hygiene`, `.scripts/check-no-cursor-coauthor.sh`, `.scripts/strip-cursor-coauthor-from-history.sh`, `.githooks/commit-msg`, and `.cursor/rules/01-git-commits.mdc` so commit messages stay free of Cursor `Co-authored-by` trailers.
- `docs/GITHUB_CI.md` — operator and CI reference for REQ-GIT-001.
- `CODE_OF_CONDUCT.md` (Contributor Covenant) linked from README and Contributing.

### Changed

- `make release-check` and `make setup-hooks` enforce / install the co-author checks (REQ-GIT-001).
- `docs/CONTRIBUTING.md` and `docs/RELEASE.md` document hooks, verification, and post-release re-check before push.
- CI matrix: pin `doctrine/doctrine-bundle` to `^2.10` on PHP 8.2/8.3 and `^3.0` on PHP 8.4/8.5 (Doctrine Bundle 3 requires PHP ^8.4).
- Dev lockfile: `friendsofphp/php-cs-fixer` → v3.95.15; demo lockfile refreshed (`twig-inspector-bundle` → v1.0.36).

## [1.1.0] - 2026-07-14

### Added

- **Named configuration profiles** under `nowo_audit_kit.profiles` for applications with multiple user entities (e.g. `App\Entity\User` and `App\Entity\Admin`).
- **`ProfileRegistry`** with O(1) class lookup and per-class resolution cache (inheritance supported).
- `default_profile` configuration key.
- Backward-compatible parameters (`nowo_audit_kit.user_class`, `enabled`, `fields`, etc.) mirroring the default profile.

### Changed

- `AuditableEntityListener` resolves timestamp and blame settings from the matching profile (by authenticated entity class; default profile for CLI/guest).
- `AuditablePropertyResolver` receives field mappings per profile at runtime instead of fixed constructor configuration.
- Configuration YAML templates and Flex recipe migrated to the `profiles` layout (flat config still accepted and normalized to `profiles.default`).
- `docs/CONFIGURATION.md`, `docs/USAGE.md`, and README document profiles and runtime resolution.

## [1.0.5] - 2026-07-14

### Added

- Demo `symfony8`: `LegacyRecord` entity with `#[Auditable(enabled: false)]` alongside audited `Article`, illustrating per-entity opt-out in the UI and smoke tests.

## [1.0.4] - 2026-07-14

### Fixed

- Root `make update-deps` now refreshes Composer dependencies in the bundle **and** every demo (REQ-MAKE-008).
- Demo `symfony8`: added `update` / `update-deps` Makefile targets for containerized `composer update`.
- Demo `symfony8`: removed unused Postgres service and `compose.override.yaml` port mapping; stack is SQLite-only (REQ-DEMO-006).
- `release-check-demos` no longer swallows demo failures during pre-release checks.

### Changed

- Demo `symfony8`: `ensure-up` copies `.env.example` to `.env` when missing so `release-check` and `composer update` post-scripts succeed.
- `docs/DEMO-FRANKENPHP.md`: documents only the maintained `demo/symfony8` demo (removed stale symfony7 / symfony8-php85 references).

## [1.0.3] - 2026-07-14

### Changed

- English PHPDoc on all public classes in `src/` (REQ-CS-001).
- `docs/SPEC-DRIVEN-DEVELOPMENT.md` completed with public API table, `REQ-*` traceability, contributor workflow, and See also (REQ-DOCS-013).
- Demo `symfony8`: commented `PORT` in `.env.example`, DNS comment in `docker-compose.yml`, `REQ-DEMO-*` anchors in Makefile.

## [1.0.2] - 2026-07-14

### Fixed

- Removed accidentally committed `demo/symfony7` and `demo/symfony8-php85` directories (including `vendor/`); only `demo/symfony8` remains.

## [1.0.1] - 2026-07-14

### Changed

- README aligned with Nowo bundle standards: badges, canonical `## Documentation` links, `## Tests and coverage`, demo and FrankenPHP notes.
- `docs/SPEC-DRIVEN-DEVELOPMENT.md` updated for v1.0.0 implementation status.
- GitHub issue templates, Spec Kit constitution, and CodeRabbit workflow comments reference **AuditKitBundle** (removed WalletQr leftovers).
- Symfony Flex recipe: `nowo-tech/audit-kit-bundle` replaces incorrect `wallet-qr-bundle` recipe.
- `demo/README.md` and `demo/symfony8/README.md` document Audit Kit demo only.
- Added `tests/Integration/` smoke tests for bundle extension wiring.

### Removed

- Stale Wallet QR demo projects `demo/symfony7` and `demo/symfony8-php85` (not part of this bundle).

## [1.0.0] - 2026-07-14

### Added

- Initial release: automatic `createdAt`, `updatedAt`, `createdBy`, and `updatedBy` fields on opt-in Doctrine entities.
- Optional traits: `TimestampableTrait`, `BlameableTrait`, `AuditableTrait`.
- Marker interfaces: `TimestampableInterface`, `BlameableInterface`, `AuditableInterface`.
- Doctrine entity listener (`prePersist` / `preUpdate`) with configurable property names.
- Per-entity opt-out via `#[Auditable(enabled: false)]`.
- Symfony configuration tree `nowo_audit_kit` (`user_class`, `fields`, `timestamp_type`, `blameable`, `timestampable`, `enabled`).
- `CurrentUserResolver` integration with Symfony Security (guest / CLI safe — blame fields stay `null`).
- Demo application for Symfony 8.x (FrankenPHP, SQLite).
- GitHub Spec Kit baseline (`specs/001-baseline/`), CI matrix (PHP 8.2–8.5, Symfony 7.0 / 7.4 / 8.0 / 8.1), and **100%** unit test coverage on `src/`.
