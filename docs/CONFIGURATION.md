# Configuration

All options live under the `nowo_audit_kit` root key.

A commented default template ships at `src/Resources/config/packages/nowo_audit_kit.yaml` in the bundle repository (and in the Symfony Flex recipe). Copy or adapt it as `config/packages/nowo_audit_kit.yaml` in your application.

## Table of contents

- [Profiles](#profiles)
  - [Field mapping (per profile)](#field-mapping-per-profile)
  - [Resolving profiles at runtime](#resolving-profiles-at-runtime)
- [Legacy flat configuration](#legacy-flat-configuration)
- [Timestamp-only or blame-only](#timestamp-only-or-blame-only)
- [Action log](#action-log)
  - [DDD host: ids instead of relations (since 1.14)](#ddd-host-ids-instead-of-relations-since-114)
- [Correlation and changes (since 2.2)](#correlation-and-changes-since-22)
- [Hash chain (since 2.3)](#hash-chain-since-23)
- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)
  - [Settings table](#settings-table)
  - [Serving them from the database](#serving-them-from-the-database)

## Profiles

Each **profile** maps a `user_class` to its own audit field mapping and feature flags. Use multiple profiles when the application has more than one authenticated user entity (for example `App\Entity\User` and `App\Entity\Admin`).

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `default_profile` | string | first profile key (after all config files are merged) | Profile used for timestamps when no authenticated user is resolved (CLI, guest) or when the user class does not match any profile. |
| `profiles` | map | `default` | Named profile definitions (at least one required). |
| `auditable_entities` | list | `[]` | Since 1.13: classes audited without any AuditKit interface or trait (the class, a parent class or an interface of your own). Each must exist. Only the fields that exist and accept the value are written (others are skipped with a warning). `#[Auditable(enabled: false)]` opts out. |
| `attribute_opt_in` | bool | `true` | Since 1.13: `#[Auditable]` alone (no interface or trait) opts a class in. Default `true` since 2.0 (1.x: `false`); set `false` to keep ignoring the attribute alone. |
| `blame_mode` | `reference`\|`id` | `reference` | Since 1.14: what the blame fields receive. `reference`: a Doctrine reference to the profile `user_class` entity (`BlameableTrait` relations, unchanged). `id`: the current security user's `getId()` as a string (never the user identifier), for plain id columns; `user_class` becomes optional and may be an interface. Since 1.15 `id` runs on the framework-free ports `CurrentActorProviderInterface` / `BlameIdResolverInterface` (defaults keep the 1.14 values; see [Usage — DDD host](USAGE.md#ddd-host)). Since 2.0, in `id` mode, a host override of `CurrentUserResolverInterface` / `BlameValueResolverInterface` while its twin keeps the default fails the container build. |

Each profile supports:

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `enabled` | bool | `true` | Enable auditing for this profile. When all profiles are disabled, the Doctrine listener is not registered. |
| `user_class` | string | — | FQCN used for `createdBy` / `updatedBy` references (must be unique across profiles). Required with `blame_mode: reference` and `blameable: true`. Since 1.14 optional with `blame_mode: id` or `blameable: false` (the profile then matches every security user: `Symfony\Component\Security\Core\User\UserInterface`); it may also be an interface. |
| `timestamp_type` | string | `datetime_immutable` | `datetime_immutable` or `datetime` |
| `timestampable` | bool | `true` | When `false`, timestamp fields are not managed for this profile. |
| `blameable` | bool | `true` | When `false`, blame fields are not managed for this profile. |

### Field mapping (per profile)

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `fields.created_at` | string | `createdAt` | Property name for creation timestamp |
| `fields.updated_at` | string | `updatedAt` | Property name for update timestamp |
| `fields.created_by` | string | `createdBy` | Property name for creation user reference |
| `fields.updated_by` | string | `updatedBy` | Property name for update user reference |

Property names must match getters/setters on the entity (e.g. `createdAt` → `getCreatedAt()` / `setCreatedAt()`).

Example with two profiles:

```yaml
nowo_audit_kit:
    default_profile: app_user
    profiles:
        app_user:
            user_class: App\Entity\User
            enabled: true
            fields:
                created_at: createdAt
                updated_at: updatedAt
                created_by: createdBy
                updated_by: updatedBy
            timestamp_type: datetime_immutable
            blameable: true
            timestampable: true
        admin:
            user_class: App\Entity\Admin
            enabled: true
            fields:
                created_at: insertedAt
                updated_at: modifiedAt
                created_by: author
                updated_by: editor
            timestamp_type: datetime_immutable
            blameable: true
            timestampable: true
```

### Resolving profiles at runtime

- **Timestamps:** the active profile is resolved from the authenticated user when possible; otherwise the `default_profile` is used (CLI, guest, or unmapped user classes).
- **Blame fields:** only set when the authenticated user matches the active profile's `user_class`. Unmapped users (for example a third-party SSO user) do not populate blame fields even if timestamps are applied via the default profile. Since 1.12, alias `Nowo\AuditKitBundle\Blame\BlameValueResolverInterface` to `SecurityUserIdBlameValueResolver` to blame such a user through its `getId()`, or to your own resolver (see USAGE, "Using it from a DDD / hexagonal application").

## Legacy flat configuration

The previous flat layout remains supported and is normalized internally to a single `default` profile:

```yaml
nowo_audit_kit:
    user_class: App\Entity\User
    fields:
        created_at: createdAt
        updated_at: updatedAt
        created_by: createdBy
        updated_by: updatedBy
    timestamp_type: datetime_immutable
    timestampable: true
    blameable: true
```

Backward-compatible parameters (`nowo_audit_kit.user_class`, `nowo_audit_kit.enabled`, etc.) mirror the **default profile** values for existing integrations.

## Timestamp-only or blame-only

Disable one category per profile:

```yaml
nowo_audit_kit:
    profiles:
        default:
            user_class: App\Entity\User
            timestampable: true
            blameable: false
```

Or use only `TimestampableTrait` / `BlameableTrait` on entities instead of `AuditableTrait`.

## Action log

Since **1.5.0**, opt-in: nothing is registered (services, Doctrine mapping, command) until `entity_class` is set. See [Usage — Action log](USAGE.md#action-log).

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `action_log.entity_class` | string\|null | `null` | Host entity extending `Nowo\AuditKitBundle\ActionLog\AbstractActionLog` (actor / subject relations to the user entity) or, since 1.14, `AbstractIdActionLog` (actor / subject id columns, no foreign key). Enables `ActionLogRecorder` and `nowo:audit-kit:action-log:purge`. Must extend one of them (checked at container build). |
| `action_log.register_mapping` | bool | `true` | Prepend the Doctrine ORM mapping `NowoAuditKitActionLog` (both superclasses) on the default entity manager. Set `false` with several entity managers and map it yourself: `vendor/nowo-tech/audit-kit-bundle/src/ActionLog` (type `attribute`) or `vendor/nowo-tech/audit-kit-bundle/src/Resources/config/doctrine/action_log` (type `xml`), prefix `Nowo\AuditKitBundle\ActionLog`. |
| `action_log.mapping` | `attribute`\|`xml` | `attribute` | Since 1.14: driver of the prepended superclass mapping. `xml` uses the shipped `*.orm.xml` files (same columns), for hosts that map everything in XML. |
| `action_log.scope_context_key` | string\|null | `null` | Context key copied into `scope` by the recorder when no scope is passed (e.g. `project_uuid`). |
| `action_log.capture_ip` | bool | `true` | Store the client IP of the current request. |
| `action_log.flush_mode` | `host`\|`isolated` | `isolated` | Since 1.15: what `recordAndFlush()` / `recordIdsAndFlush()` flush. `isolated` (default since 2.0, REQ-ARCH-001 rule 6): only the new row, through a short-lived entity manager of the bundle on the same connection; the application unit of work is neither flushed nor cleared, so your pending changes stay pending. Use DBAL savepoints (`use_savepoints: true`, always on with DBAL 4) so a failed isolated write inside your transaction does not mark it rollback-only. `host` (the 1.x default, an explicit choice since 2.0): the entity manager that maps the action log class, with every pending change of the application. See [Usage — Action log flush mode](USAGE.md#action-log-flush-mode-since-115). |
| `action_log.changes.secret_fields` | list of strings | `[]` | Since 2.2: field names always stored as secrets (`{changed: true}`), whatever the policy says (case-insensitive). See [Correlation and changes](#correlation-and-changes-since-22). |
| `action_log.changes.secret_pattern` | regex | `/password\|passwd\|passphrase\|pwd\|secret\|token\|key\|dsn\|credential\|private\|auth\|cookie\|session\|bearer\|otp\|salt\|signature\|cvv/i` | Since 2.2: secret-looking field names (a generous heuristic): masked without a policy, refused as `plain`, stored as secrets as `long_text`, masked as nested array keys. |
| `action_log.changes.max_string_length` | int ≥ 1 | `500` | Since 2.2: longer strings are stored as their lengths only. |
| `action_log.changes.max_bytes` | int ≥ 64 | `16384` | Since 2.2: largest JSON of one change set, measured on the unescaped UTF-8 JSON (the stored text can be larger); further fields are cut field by field. |
| `action_log.purge.older_than_days` | int ≥ 1 | `90` | Default `--older-than-days`. Since 2.5 read on every run through the settings port ([Runtime settings](#runtime-settings-req-runtime-004)). |
| `action_log.purge.batch_size` | int ≥ 1 | `1000` | Default `--batch-size` (rows per keyset batch). Since 2.5 read on every run through the settings port; clamped to 1..100000. |
| `runtime_settings.source` | `config`\|`instance_settings` | `config` | Since 2.5 (REQ-RUNTIME-004, env-only): where the runtime settings come from. |
| `action_log.purge.actions` | list of strings | `[]` | Actions purged when the command gets no `--action` (e.g. page views). Empty: `--action` or `--all-actions` is required. |

```yaml
nowo_audit_kit:
    profiles:
        default:
            user_class: App\Entity\User   # target of actor / subject
    action_log:
        entity_class: App\Entity\UserAction
        scope_context_key: project_uuid
        purge:
            older_than_days: 90
            actions: [project.opened, issue.opened]
```

Container parameters: `nowo_audit_kit.action_log.enabled`, and when enabled `nowo_audit_kit.action_log.entity_class`, `.scope_context_key`, `.capture_ip`, `.flush_mode` (since 1.15), `.purge.older_than_days`, `.purge.batch_size`, `.purge.actions`.

### DDD host: ids instead of relations (since 1.14)

Opt-in; the defaults above are unchanged. A host whose domain is mapped in XML, whose firewall user is not a Doctrine
entity, or whose users live in another bounded context:

```yaml
nowo_audit_kit:
    blame_mode: id                       # createdBy / updatedBy receive the user id string; no user_class needed
    auditable_entities:
        - App\Domain\Invoice\Invoice    # no bundle interface, trait or attribute in the domain
    action_log:
        entity_class: App\Infrastructure\Persistence\AuditEntry   # extends AbstractIdActionLog
        mapping: xml                     # superclass mapping from the shipped XML
```

See [Usage — Using it from a DDD / hexagonal application](USAGE.md#using-it-from-a-ddd--hexagonal-application).

## Correlation and changes (since 2.2)

See [Usage — Traceability](USAGE.md#traceability-since-22).

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `correlation.provider` | bool | `false` | Cannot be combined with your own binding of the interface (the container build fails). Register the bundle's `CorrelationIdHolder` as `Nowo\CorrelationContract\CorrelationIdProviderInterface` with its listeners (one id per main request, console command and received message). Leave `false` and alias the interface when your application has a provider; with neither, the contract's `NullCorrelationIdProvider` is used (no id). |
| `correlation.header_name` | HTTP token | `X-Correlation-Id` | Header of responses, outgoing requests and e-mails (e.g. `X-Request-Id`). Invalid names fail the configuration. |
| `correlation.inbound_headers` | list of strings | `[]` | With `provider: true`: request headers adopted as the incoming id, in order (`traceparent` gives its trace-id), e.g. `[X-Correlation-Id, traceparent]`. Off by default: every request gets a new id. If you opt in, your edge proxy **must** strip or overwrite these headers on requests from the internet. |
| `correlation.inbound_trusted_proxies_only` | bool | `true` | With `provider: true` and `inbound_headers` set: read them only from trusted proxies (`framework.trusted_proxies`). This checks the connection, not the header. |
| `correlation.response_header_paths` | list of strings | `[]` | With `provider: true`: path prefixes whose main responses carry `header_name`. |
| `correlation.messenger_child_ids` | bool | `false` | With `provider: true`: a received message runs under a new id with `caused_by` = the dispatching id (default: under the dispatching id). |
| `correlation.http_client` | bool | `false` | Decorate `http_client` so outgoing requests carry `header_name` (needs symfony/http-client). Every API called receives the id: enable it for services you own. |
| `correlation.mailer` | bool | `false` | Add `header_name` with the current id to outgoing e-mails, unless already set (needs symfony/mailer). Every recipient receives the id. |
| `correlation.monolog` | bool | `true` | Add `correlation_id` / `caused_by` to Monolog 3 records (`monolog.processor` tag; only when monolog/monolog is installed). |

```yaml
nowo_audit_kit:
    correlation:
        provider: true
        response_header_paths: [/api]
        http_client: true
    action_log:
        entity_class: App\Entity\UserAction   # implements TraceableActionLogInterface
        changes:
            secret_fields: [iban]
```

Services: `nowo_audit_kit.correlation.messenger_middleware` (when symfony/messenger is installed; add it to a bus),
`Nowo\AuditKitBundle\Change\ChangeSetBuilder`, `Nowo\AuditKitBundle\Timeline\TimelineMerger` (tag
`nowo_audit_kit.timeline_source`), and with the action log `Nowo\AuditKitBundle\Timeline\ActionLogTimelineSource`.

## Hash chain (since 2.3)

Tamper-evident sealing of the action log; see [SEALING.md](SEALING.md). Off by default. While `enabled` is `false`
every chain port (`AuditSealerInterface`, `AuditChainVerifierInterface`, `AuditCheckpointWriterInterface`,
`AuditRedactorInterface`, `AuditChainReaderInterface`, `AuditChainAnchorInterface`) is still registered and resolves to
`Nowo\AuditKitBundle\Seal\NullAuditChain` (no-op: empty chain, `enabled()` false, `checkpoint()` only runs the
delete), so you can inject them without nullables. No table, command or handler is registered then.

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `sealing.enabled` | bool | `false` | Compile-time switch: register the DBAL chain services, the commands `nowo:audit-kit:seal` / `verify` / `anchor`, the Messenger handlers and the schema listener. Needs `action_log.entity_class` and symfony/lock. Must be a literal boolean: an env value (`%env(bool:...)%`) is a container error since 2.4.0 — use `active`. |
| `sealing.active` | bool (env) | `true` | Since 2.4.0: runtime switch while `enabled` is on; accepts `'%env(bool:AUDIT_SEAL_ACTIVE)%'` (the bundle defines `env(AUDIT_SEAL_ACTIVE): 'true'` unless you define that parameter; another variable name needs its own default, or every port fails to build while it is unset). While false nothing is sealed, verified or anchored (the `verify` / `anchor` commands warn and exit 3, the ports log `audit.chain.inactive`), `enabled()` is false, and deletes through `checkpoint()` (also the purge) and `redact()` / `redactInvolving()` still take the seal lock and record the sealed rows they remove or mark (nothing written when there are none). See [SEALING.md](SEALING.md#runtime-switch). |
| `sealing.table_prefix` | string | `nowo_audit_` | Prefix of `<prefix>seal`, `<prefix>checkpoint`, `<prefix>anchor` (lowercase letters, digits, `_`). |
| `sealing.batch_size` | int | `500` | Rows sealed per transaction (1–5000). |
| `sealing.settle_seconds` | int | `2` | Rows younger than this (`created_at`) wait for the next run. |
| `sealing.lookback_ids` | int | `10000` | Ids below the highest sealed id still searched for unsealed rows (late commits). |
| `sealing.start_after_id` | int\|null | `null` | Never seal log rows with an id up to this value (`null`: rows written before 2.3 are sealed too, oldest first). |
| `sealing.unsealed_grace_seconds` | int | `3600` | Verification reports `unsealed_row` for a log row without a seal row older than `settle_seconds` plus this, below the look-back window, or dated further in the future than this; the sealer seals such future-dated rows at once. |
| `sealing.verify_batch_size` | int | `1000` | Seal rows read per verification batch. |
| `sealing.lock_factory` | service id | `lock.factory` | Symfony Lock factory. Use a store shared by every server (e.g. Redis or DBAL) in production; flock is fine on one host. |
| `sealing.lock_key` | string\|null | `null` | Key of the **one** lock used by `seal()`, `checkpoint()`, `redact()` and `redactInvolving()` (`null`: `nowo_audit_kit.seal.<table_prefix>`). |
| `sealing.lock_ttl` | int | `300` | Lock TTL in seconds, refreshed after each batch. |
| `sealing.lock_wait_seconds` | int | `30` | How long `checkpoint()`, `redact()` and `redactInvolving()` wait for the lock before `SealLockedException` (`CONFLICT_001`). The sealer never waits. |
| `sealing.fields.*` | — | — | Shipped default names the entity does not map (e.g. `actorId` / `subjectId` on an `AbstractActionLog` subclass, `actor` / `subject` on an `AbstractIdActionLog` one, the traceability fields on a log without them) are skipped, also when listed explicitly. Any other name the entity does not map fails at first use. |
| `sealing.fields.plain` | list | `[action, scope, correlationId, causedBy, createdAt]` | Properties hashed as they are. |
| `sealing.fields.keys` | list | `[changes]` | JSON properties whose top-level keys are hashed as plain values. |
| `sealing.fields.personal` | list | `[actor, actorId, subject, subjectId, ipAddress, context, changes]` | Properties hashed only through `pii_digest`. |
| `sealing.signing.algorithm` | `none`\|`hmac-sha256`\|`ed25519` | `none` | Signature of head anchors and of checkpoint / redaction entries (verification then requires it). Use a key in production: without one a database writer can append a forged checkpoint after the latest anchor. |
| `sealing.signing.key` | string\|null | `null` | HMAC secret (≥ 32 bytes) or base64 Ed25519 secret key (public half must match its seed) / seed. Use a secret (`%env(...)%`). |
| `sealing.signing.key_id` | string | `default` | Stored with each anchor. |
| `sealing.signing.service` | service id\|null | `null` | Your `AuditSealKeyProviderInterface` (overrides algorithm / key). |
| `sealing.signing.allow_unsigned` | bool | `false` | Since 2.4.0: with algorithm `none` (no `service`) and `kernel.debug` false, every active call that writes or verifies chain entries throws `SealNotReadyException`, and erasure and deletes do too (active or not) when they would write a chain entry or remove a sealed row. `true` keeps the warning-only behaviour of 2.3.0. Dev / test (`kernel.debug` true) are not affected. |

Messenger (`SealAuditChainMessage`, `VerifyAuditChainMessage`): handled synchronously unless you route them; transient failures follow the transport's retry strategy, `SealNotReadyException` is not retried, failed messages go to the failure transport. See [SEALING.md](SEALING.md#messenger).

```yaml
nowo_audit_kit:
    action_log:
        entity_class: App\Entity\UserAction
    sealing:
        enabled: true
        active: '%env(bool:AUDIT_SEAL_ACTIVE)%'
        lock_factory: app.shared_lock_factory
        fields:
            plain: [action, scope, projectUuid, correlationId, causedBy, createdAt]
        signing:
            algorithm: ed25519
            key: '%env(AUDIT_SEAL_KEY)%'
            key_id: '2026-11'
```

## Runtime settings (REQ-RUNTIME-004)

Since 2.5 the two env-style settings that are not security controls are served by one port,
`Nowo\AuditKitBundle\Settings\AuditKitConfigProviderInterface::current(): AuditKitConfig`. `nowo:audit-kit:action-log:purge`
asks it on every run, never when the container is built, so a value saved in the database applies to the next run
without a cache clear or a worker restart (FrankenPHP worker mode, no kernel reset). The same list is exposed in code as
`AuditKitSettings::SETTINGS` / `AuditKitSettings::settings()`, and `AuditKitSettings::runtimeKeys()` lists the keys the
port serves.

### Settings table

**Served by the port (may come from the database).** The key is the Instance Settings field of the `audit_kit` section.

| Key | Configuration | Type and range | Default | Secret | Env-only |
| --- | --- | --- | --- | --- | --- |
| `purge_older_than_days` | `action_log.purge.older_than_days` | int, 1..36500 from the database (a configured value only has to be ≥ 1). The stored value is **floored at the configured** `action_log.purge.older_than_days` (`max(stored, configured)`): it can keep rows longer, never shorter; if the configured value is null or unreadable the purge refuses to run. It deletes data, so it **fails closed**: a stored value outside the range, not an integer, or a store that cannot be read makes the purge refuse to run (exit 2, nothing deleted) instead of using a default. | `90` | no | no |
| `purge_batch_size` | `action_log.purge.batch_size` | int, clamped to 1..100000 (a stored non-integer falls back to the configured value) | `1000` | no | no |

An explicit `--older-than-days` / `--batch-size` on the command line always wins over the port.

**Env-only (rule 6): read when the container is built, never from the database.** The bundle owns no secret.

| Key | Type | Default | Secret | Why env-only |
| --- | --- | --- | --- | --- |
| `runtime_settings.source` | `config` \| `instance_settings` | `config` | no | selects the provider (wiring) |
| `action_log.scope_context_key` | string\|null | `null` | no | names the context key copied into `scope`; selects wiring of a column, not a tunable |
| `action_log.purge.actions` | list of strings | `[]` | no | the scope of what the purge deletes: widening it from the database would let a settings editor delete audit rows (a deletion scope is a security control) |

The remaining options (profiles, `entity_class`, `flush_mode`, `capture_ip`, `changes.*`, `correlation.*`, `sealing.*`,
mapping) are compile-time wiring or security controls and are not served by the port.

### Serving them from the database

- **Do nothing**: the configuration (and the `%env()%` values in it) serves the settings, exactly as in 2.4.
- **Instance Settings** (`nowo-tech/instance-settings-bundle` `^1.25` installed and enabled):

  ```yaml
  nowo_audit_kit:
      runtime_settings:
          source: instance_settings
  ```

  The `audit_kit` section appears in the settings admin (7 languages). A field left empty falls back to the
  configuration. Without the bundle the build fails.
- **Your own store**: alias the port to your service (no other override is needed):

  ```yaml
  services:
      Nowo\AuditKitBundle\Settings\AuditKitConfigProviderInterface: '@App\Audit\DbAuditKitConfigProvider'
  ```

  Return an `AuditKitConfig`; the bundle validates it again (a retention that is not a whole number of days of at least
  one is `null`, and the purge refuses to run). Keep the implementation worker-safe: no memo across requests, or reset
  it on `kernel.reset`.
