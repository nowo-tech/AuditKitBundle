# Code inventory — traceability

**Baseline spec**: [`spec.md`](spec.md)  
**Package**: `nowo-tech/audit-kit-bundle`  
**Last audited**: 2026-12-17 (2.5 runtime settings `src/Settings/*` mapped, FR-RUNTIME-001; 2.3–2.4 hash chain `src/Seal/*` mapped, FR-SEAL-001..012; 2026-11-28 2.2 traceability part A, spec [`006`](../006-traceability/spec.md); 2026-11-27 2.1 read port added; 1.11–1.16 sources added 2026-11-16; 2026-10-28: specs [`002`](../002-doctrine-helpers/spec.md)–[`005`](../005-sql-fulltext/spec.md) included)  
**Status**: Implemented

## Symfony config, views and translations (`src/Resources/`)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Resources/config/services.yaml` | DI wiring | FR-ORM-001, FR-SEC-002, FR-SEC-003 | Mapped |
| `Resources/config/packages/nowo_audit_kit.yaml` | Default config template | FR-CFG-002 | Mapped |
| `Resources/config/action_log.yaml` | Action log services (opt-in) | 003 FR-AL-004, FR-AL-006 | Mapped |
| `Resources/views/action_log/_timeline.html.twig` | Timeline partial | 003 FR-AL-008 | Mapped |
| `Resources/views/action_log/_avatar.html.twig` | Actor/subject picture partial | FR-AVATAR-001 | Mapped |
| `Resources/config/doctrine/action_log/AbstractActionLog.orm.xml` | XML mapping (DDD hosts) | 003 FR-AL-001, FR-ID-001 | Mapped |
| `Resources/config/doctrine/action_log/AbstractIdActionLog.orm.xml` | XML mapping (DDD hosts) | FR-ID-001 | Mapped |
| `Resources/translations/NowoAuditKitBundle.en.yaml` | Timeline strings (English) | 003 FR-AL-008 | Mapped |
| `Resources/translations/NowoAuditKitBundle.es.yaml` | Timeline strings (Spanish) | 003 FR-AL-008 | Mapped |
| `Resources/translations/NowoAuditKitBundle.it.yaml` | Timeline strings (Italian) | 003 FR-AL-008 | Mapped |
| `Resources/translations/NowoAuditKitBundle.fr.yaml` | Timeline strings (French) | 003 FR-AL-008 | Mapped |
| `Resources/translations/NowoAuditKitBundle.pt.yaml` | Timeline strings (Portuguese) | 003 FR-AL-008 | Mapped |
| `Resources/translations/NowoAuditKitBundle.de.yaml` | Timeline strings (German) | 003 FR-AL-008 | Mapped |
| `Resources/translations/NowoAuditKitBundle.nl.yaml` | Timeline strings (Dutch) | 003 FR-AL-008 | Mapped |

## PHP — bundle core

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `NowoAuditKitBundle.php` | Bundle entry | FR-BUNDLE-001 | Mapped |
| `DependencyInjection/Configuration.php` | Config tree | FR-CFG-001, FR-CFG-003 | Mapped |
| `DependencyInjection/NowoAuditKitExtension.php` | DI extension | FR-CFG-002, FR-CFG-003 | Mapped |
| `DependencyInjection/Compiler/TwigPathsPass.php` | `@NowoAuditKitBundle` Twig namespace, app override first | FR-TWIG-001 | Mapped |
| `DependencyInjection/Compiler/BlamePortsPass.php` | BC for 1.14 port overrides in id mode | FR-BLAME-ID-001 | Mapped |
| `DependencyInjection/Compiler/CorrelationMiddlewareOrderPass.php` | Correlation middleware before `dispatch_after_current_bus` (2.2) | 006 FR-TR-013 | Mapped |
| `DependencyInjection/Compiler/CorrelationProviderPass.php` | Null correlation provider only when nothing binds the port (2.2) | 006 FR-TR-001 | Mapped |

## PHP — contracts & traits

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Model/TimestampableInterface.php` | Entity contract | FR-CONTRACT-001 | Mapped |
| `Model/BlameableInterface.php` | Entity contract | FR-CONTRACT-002 | Mapped |
| `Model/AuditableInterface.php` | Marker interface | FR-CONTRACT-003 | Mapped |
| `Model/TimestampableTrait.php` | Doctrine trait | FR-TRAIT-001 | Mapped |
| `Model/BlameableTrait.php` | Doctrine trait | FR-TRAIT-002 | Mapped |
| `Model/AuditableTrait.php` | Combined trait | FR-TRAIT-003 | Mapped |
| `Model/AuditUserInterface.php` | Blame association target | FR-TRAIT-002 | Mapped |
| `Model/PublicUuidInterface.php` | Public UUID contract | 002 FR-UUID-001 | Mapped |
| `Model/PublicUuidTrait.php` | Public UUID column | 002 FR-UUID-002 | Mapped |
| `Model/CreatedAtImmutableTrait.php` | Append-only created-at | 002 FR-CREATED-001 | Mapped |
| `Model/ReferenceId.php` | User reference to id string | FR-ID-001, FR-KEY-001 | Mapped |

## PHP — profiles

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Profile/ProfileSettings.php` | Named profile DTO | FR-PROFILE-001 | Mapped |
| `Profile/ProfileRegistry.php` | Resolve profile by user class | FR-PROFILE-002 | Mapped |
| `Profile/UnknownProfileException.php` | Invalid default/profile name | FR-PROFILE-003 | Mapped |

## PHP — Doctrine & security

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Doctrine/AuditableEntityListener.php` | prePersist/preUpdate | FR-ORM-001, FR-ORM-004, FR-ORM-006, FR-OBS-001 | Mapped |
| `Doctrine/AuditablePropertyResolver.php` | Field name resolution | FR-ORM-003 | Mapped |
| `Doctrine/AuditableDoctrineListener.php` | Global prePersist/preUpdate | FR-ORM-001 | Mapped |
| `Doctrine/PublicUuidListener.php` | Public UUID prePersist | 002 FR-UUID-003 | Mapped |
| `Doctrine/SqlLike.php` | LIKE escaping | 002 FR-LIKE-001 | Mapped |
| `Doctrine/SqlFulltext.php` | FULLTEXT / LIKE search condition, snippets | 005 FR-FT-001 | Mapped |
| `Doctrine/KeysetDelete.php` | Keyset batch delete (DBAL) | 004 FR-KD-001 | Mapped |
| `Security/CurrentUserResolver.php` | Current user | FR-SEC-001, FR-SEC-002, FR-SEC-003 | Mapped |
| `Security/CurrentUserResolverInterface.php` | Current user port | FR-BLAME-001 | Mapped |
| `Security/CurrentActorProviderInterface.php` | Framework-free actor port | FR-BLAME-ID-001 | Mapped |
| `Security/SecurityCurrentActorProvider.php` | Default actor provider | FR-BLAME-ID-001, FR-SEC-003 | Mapped |
| `Security/AuditActor.php` | Actor value object | FR-BLAME-ID-001 | Mapped |
| `Blame/BlameValueResolverInterface.php` | Blame value port | FR-BLAME-001 | Mapped |
| `Blame/EntityReferenceBlameValueResolver.php` | Default: Doctrine reference | FR-BLAME-001, FR-ORM-006 | Mapped |
| `Blame/UserIdBlameValueResolver.php` | Identifier, no reference | FR-BLAME-001 | Mapped |
| `Blame/SecurityUserIdBlameValueResolver.php` | Identifier of a non-entity firewall user | FR-BLAME-001 | Mapped |
| `Blame/BlameIdResolverInterface.php` | Id-mode blame port | FR-BLAME-ID-001 | Mapped |
| `Blame/ActorIdBlameIdResolver.php` | Default id-mode blame | FR-BLAME-ID-001 | Mapped |
| `Doctrine/ReferenceCollationListener.php` | Binary NO PAD on id columns | FR-KEY-001 | Mapped |
| `Collation/ActionLogExactKeyColumns.php` | Identity-key declaration | FR-KEY-001 | Mapped |

## PHP — action log

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `ActionLog/AbstractActionLog.php` | Mapped superclass | 003 FR-AL-001, FR-AL-002 | Mapped |
| `ActionLog/ActionLogRecorder.php` | Recorder | 003 FR-AL-004 | Mapped |
| `ActionLog/ActionLogRepository.php` | Filters, keyset purge | 003 FR-AL-005, 004 FR-KD-006 | Mapped |
| `ActionLog/ActionLogCriteria.php` | Filter value object | 003 FR-AL-005 | Mapped |
| `ActionLog/Command/PurgeActionLogCommand.php` | Purge command | 003 FR-AL-006 | Mapped |
| `ActionLog/AbstractIdActionLog.php` | Id-mode mapped superclass | FR-ID-001 | Mapped |
| `ActionLog/ActionLogEntryInterface.php` | Shared read model | FR-ID-001 | Mapped |
| `ActionLog/ActionLogCursor.php` | Keyset position in a newest-first action log listing (since 2.1): the `createdAt` and `id` of the last row a page returned. | FR-READ-001 | Mapped |
| `ActionLog/ActionLogPage.php` | One newest-first page of `ActionLogView` rows (since 2.1). | FR-READ-001 | Mapped |
| `ActionLog/ActionLogReader.php` | Default `ActionLogReaderInterface` (since 2.1): forwards to the repository of the configured action log entity when it extends `ActionLogRepository` ( | FR-READ-001 | Mapped |
| `ActionLog/ActionLogReaderInterface.php` | Read port over the action log (since 2.1, REQ-ARCH-001 / DDD-host B7): lists, counts and pages rows without the host writing DQL over the log entity or extendin | FR-READ-001 | Mapped |
| `ActionLog/ActionLogView.php` | Immutable snapshot of one action log row, returned by `ActionLogReaderInterface` (since 2.1). | FR-READ-001 | Mapped |
| `ActionLog/ActionLogRecorderInterface.php` | Recording port | FR-ID-001, 003 FR-AL-004 | Mapped |
| `ActionLog/ActionLogIdRecorderInterface.php` | Id recording port | FR-ID-001 | Mapped |

## PHP — traceability (2.2)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `ActionLog/TraceableActionLogInterface.php` | Opt-in traceability columns | 006 FR-TR-005 | Mapped |
| `ActionLog/TraceableActionLogTrait.php` | Properties / accessors of the columns | 006 FR-TR-005 | Mapped |
| `Doctrine/TraceableActionLogMetadataListener.php` | Maps the columns and the `correlation_id` index | 006 FR-TR-005 | Mapped |
| `Change/ChangeSet.php` | Before → after value | 006 FR-TR-007 | Mapped |
| `Change/ChangeSetBuilder.php` | Masking and bounds | 006 FR-TR-007 | Mapped |
| `Change/UnsafeTraceableFieldException.php` | Guard on secret-looking `plain` fields | 006 FR-TR-007 | Mapped |
| `Correlation/CorrelationContextProviderInterface.php` | Optional causation port | 006 FR-TR-001, FR-TR-006 | Mapped |
| `Correlation/CorrelationIdHolder.php` | Opt-in reset-safe provider | 006 FR-TR-001, FR-TR-003 | Mapped |
| `Correlation/InboundCorrelationId.php` | Trusted inbound id | 006 FR-TR-002 | Mapped |
| `Correlation/CorrelationRequestSubscriber.php` | Id per main request, response header | 006 FR-TR-002, FR-TR-003 | Mapped |
| `Correlation/CorrelationConsoleSubscriber.php` | Id per command | 006 FR-TR-003 | Mapped |
| `Correlation/Messenger/CorrelationMiddleware.php` | Stamp / restore | 006 FR-TR-004 | Mapped |
| `Correlation/Monolog/CorrelationLogProcessor.php` | Log record fields | 006 FR-TR-003 | Mapped |
| `Correlation/HttpClient/CorrelationHttpClient.php` | Outgoing header | 006 FR-TR-003 | Mapped |
| `Correlation/Mailer/CorrelationMailerListener.php` | E-mail header | 006 FR-TR-011 | Mapped |
| `Timeline/TimelineSourceInterface.php` | Contributor contract | 006 FR-TR-009 | Mapped |
| `Timeline/TimelineEvent.php` | Entry value | 006 FR-TR-009 | Mapped |
| `Timeline/TimelineSubject.php` | Subject value | 006 FR-TR-009 | Mapped |
| `Timeline/TimelineCriteria.php` | Filters | 006 FR-TR-009 | Mapped |
| `Timeline/TimelineCursor.php` | Keyset cursor | 006 FR-TR-009 | Mapped |
| `Timeline/TimelinePage.php` | Page value | 006 FR-TR-009 | Mapped |
| `Timeline/TimelineMerger.php` | Stable merge | 006 FR-TR-009 | Mapped |
| `Timeline/ActionLogTimelineSource.php` | Action log as a source | 006 FR-TR-008, FR-TR-009 | Mapped |

## PHP — avatars and Twig

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Avatar/ActionLogAvatarResolverInterface.php` | Avatar URL port | FR-AVATAR-001 | Mapped |
| `Avatar/NullActionLogAvatarResolver.php` | Default: no picture | FR-AVATAR-001 | Mapped |
| `Avatar/ActionLogAvatars.php` | Per-request batch + memo | FR-AVATAR-001, FR-SEC-003 | Mapped |
| `Avatar/ActionLogAvatarsResetSubscriber.php` | Memo cleared at boundaries | FR-AVATAR-001 | Mapped |
| `Avatar/AuditAvatarKey.php` | Resolver key | FR-AVATAR-001 | Mapped |
| `Avatar/AvatarUrlPolicy.php` | Safe URL policy | FR-AVATAR-001 | Mapped |
| `Twig/ActionLogAvatarExtension.php` | `nowo_audit_kit_prime_avatars` | FR-AVATAR-001 | Mapped |

## PHP — attributes

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Attribute/Auditable.php` | Per-entity opt-out | US-04 | Mapped |

## PHP — hash chain: ports and values (2.3)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Seal/AuditSealerInterface.php` | Sealer port | FR-SEAL-001, FR-SEAL-002 | Mapped |
| `Seal/AuditChainVerifierInterface.php` | Verifier port (chain, anchor) | FR-SEAL-001, FR-SEAL-003 | Mapped |
| `Seal/AuditCheckpointWriterInterface.php` | Checkpoint port (before deletes) | FR-SEAL-001, FR-SEAL-004 | Mapped |
| `Seal/AuditRedactorInterface.php` | Redaction port (erasure) | FR-SEAL-001, FR-SEAL-005 | Mapped |
| `Seal/AuditChainReaderInterface.php` | Read port (head, seals, checkpoints, anchors) | FR-SEAL-001, FR-SEAL-012 | Mapped |
| `Seal/AuditChainAnchorInterface.php` | Head anchor port | FR-SEAL-001, FR-SEAL-006 | Mapped |
| `Seal/AuditSealKeyProviderInterface.php` | Signing key SPI | FR-SEAL-007 | Mapped |
| `Seal/NullAuditChain.php` | All ports while `sealing.enabled` is off | FR-SEAL-001 | Mapped |
| `Seal/AuditCheckpoint.php` | Checkpoint value | FR-SEAL-004 | Mapped |
| `Seal/BreakReason.php` | Break reasons enum | FR-SEAL-003 | Mapped |
| `Seal/BrokenLink.php` | First broken entry value | FR-SEAL-003 | Mapped |
| `Seal/ChainAnchor.php` | Anchor value + signed payload | FR-SEAL-006 | Mapped |
| `Seal/ChainHead.php` | Chain head value | FR-SEAL-002, FR-SEAL-012 | Mapped |
| `Seal/SealRecord.php` | Seal row value | FR-SEAL-012 | Mapped |
| `Seal/SealRunResult.php` | Seal run value | FR-SEAL-002 | Mapped |
| `Seal/VerificationResult.php` | Verification value | FR-SEAL-003 | Mapped |
| `Seal/CanonicalForm.php` | Canonical form v1 (encode, canonical JSON, digests) | FR-SEAL-002 | Mapped |
| `Seal/SealAlgorithm.php` | Algorithm constants, hashing, genesis | FR-SEAL-002 | Mapped |
| `Seal/SealFieldMap.php` | Plain / keys / personal field lists | FR-SEAL-002 | Mapped |
| `Seal/SealSchema.php` | Seal and anchor tables | FR-SEAL-008 | Mapped |
| `Seal/SealLockedException.php` | `CONFLICT_001` / `CONFLICT_002` lock conflict | FR-SEAL-009 | Mapped |

## PHP — hash chain: runtime switch and signing (2.3–2.4)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Seal/SealActivation.php` | Runtime switch `sealing.active` + production guard (2.4) | FR-SEAL-010 | Mapped |
| `Seal/SwitchableAuditChain.php` | Ports behind the runtime switch (2.4) | FR-SEAL-010, FR-SEAL-004, FR-SEAL-005 | Mapped |
| `Seal/SealNotReadyException.php` | Misconfiguration, unrecoverable for Messenger (2.4) | FR-SEAL-010, FR-SEAL-011 | Mapped |
| `Seal/Signing/HmacSealKeyProvider.php` | HMAC-SHA-256 key provider | FR-SEAL-007 | Mapped |
| `Seal/Signing/Ed25519SealKeyProvider.php` | Ed25519 key provider | FR-SEAL-007 | Mapped |

## PHP — hash chain: DBAL services (2.3–2.4)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Seal/Dbal/ActionLogTable.php` | Action log table / columns from ORM metadata | FR-SEAL-002 | Mapped |
| `Seal/Dbal/SealStore.php` | Chain store (head, append entry, normalised values) | FR-SEAL-002, FR-SEAL-009 | Mapped |
| `Seal/Dbal/SealedField.php` | Sealed field descriptor | FR-SEAL-002 | Mapped |
| `Seal/Dbal/SealLock.php` | One seal lock (acquire, wait, refresh) | FR-SEAL-009 | Mapped |
| `Seal/Dbal/DbalAuditSealer.php` | Sealer (locking read, batches) | FR-SEAL-002, FR-SEAL-009 | Mapped |
| `Seal/Dbal/DbalAuditChainVerifier.php` | Verifier (keyset batches, events, unsigned warning) | FR-SEAL-003 | Mapped |
| `Seal/Dbal/DbalAuditCheckpointWriter.php` | Checkpoint writer (delete under the lock, exact pruned rows) | FR-SEAL-004, FR-SEAL-010 | Mapped |
| `Seal/Dbal/DbalAuditRedactor.php` | Redactor (salt dropped, redaction entry) | FR-SEAL-005, FR-SEAL-010 | Mapped |
| `Seal/Dbal/DbalAuditChainReader.php` | Reader | FR-SEAL-012 | Mapped |
| `Seal/Dbal/DbalAuditChainAnchor.php` | Head anchors (stored, logged, signed) | FR-SEAL-006 | Mapped |
| `Seal/Dbal/SealSchemaListener.php` | Adds the tables to the generated schema | FR-SEAL-008 | Mapped |

## PHP — runtime settings (2.5)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Settings/AuditKitConfigProviderInterface.php` | Port: `current(): AuditKitConfig`, one worker-safe snapshot | FR-RUNTIME-001 | Mapped |
| `Settings/AuditKitConfig.php` | Runtime settings value object | FR-RUNTIME-001 | Mapped |
| `Settings/ConfiguredAuditKitConfigProvider.php` | Default provider: bundle configuration and env | FR-RUNTIME-001 | Mapped |
| `Settings/InstanceSettingsAuditKitConfigProvider.php` | Provider of `runtime_settings.source: instance_settings` | FR-RUNTIME-001 | Mapped |
| `Settings/AuditKitRuntimeSettingsSection.php` | The `audit_kit` Instance Settings section | FR-RUNTIME-001 | Mapped |
| `Settings/AuditKitSettings.php` | Catalogue of the settings (type, default, secret, `source: port` / `config`) | FR-RUNTIME-001 | Mapped |

## PHP — hash chain: CLI, Messenger and events (2.3–2.4)

| Source file | Spec section | Requirement IDs | Status |
| --- | --- | --- | --- |
| `Seal/Command/SealAuditChainCommand.php` | `nowo:audit-kit:seal` | FR-SEAL-011 | Mapped |
| `Seal/Command/VerifyAuditChainCommand.php` | `nowo:audit-kit:verify` (exit 1 broken, 3 inactive) | FR-SEAL-011, FR-SEAL-003 | Mapped |
| `Seal/Command/AnchorAuditChainCommand.php` | `nowo:audit-kit:anchor` (exit 3 inactive) | FR-SEAL-011, FR-SEAL-006 | Mapped |
| `Seal/Messenger/SealAuditChainMessage.php` | Seal message | FR-SEAL-011 | Mapped |
| `Seal/Messenger/SealAuditChainHandler.php` | Seal handler | FR-SEAL-011 | Mapped |
| `Seal/Messenger/VerifyAuditChainMessage.php` | Verify message | FR-SEAL-011 | Mapped |
| `Seal/Messenger/VerifyAuditChainHandler.php` | Verify handler | FR-SEAL-011 | Mapped |
| `Seal/Event/AuditChainVerifiedEvent.php` | Every verification run | FR-SEAL-003 | Mapped |
| `Seal/Event/AuditChainBrokenEvent.php` | A break | FR-SEAL-003 | Mapped |
| `Seal/Event/AuditChainAnchoredEvent.php` | A new anchor | FR-SEAL-006 | Mapped |

## Coverage summary

| Category | Files | Mapped |
| --- | ---: | ---: |
| Symfony config, views and translations | 14 | 14 |
| PHP — bundle core | 7 | 7 |
| PHP — contracts & traits | 11 | 11 |
| PHP — profiles | 3 | 3 |
| PHP — Doctrine & security | 20 | 20 |
| PHP — action log | 14 | 14 |
| PHP — traceability (2.2) | 23 | 23 |
| PHP — avatars and Twig | 7 | 7 |
| PHP — attributes | 1 | 1 |
| PHP — hash chain: ports and values (2.3) | 21 | 21 |
| PHP — hash chain: runtime switch and signing (2.3–2.4) | 5 | 5 |
| PHP — hash chain: DBAL services (2.3–2.4) | 11 | 11 |
| PHP — hash chain: CLI, Messenger and events (2.3–2.4) | 10 | 10 |
| PHP — runtime settings (2.5) | 6 | 6 |
| **Total production sources** | **153** | **153** |

Audit command (production count): `find src -type f ! -name '*.test.*' | wc -l` → **153** (2026-12-17, 2.5.x: runtime settings `src/Settings/*`, 6 files; 147 on 2026-11-29, 2.4.0: hash chain `src/Seal/*`, 47 files; 100 on 2026-11-28, 2.2 traceability A; 75 on 2026-11-27, 2.1.0; 75 on 2026-11-22; 70 on 2026-11-16).
