# Tamper-evident action log (hash chain)

Since 2.3.0. Opt-in (`nowo_audit_kit.sealing.enabled: true`, needs `action_log.entity_class` and `symfony/lock`).

While `sealing.enabled` is `false` every port below is still registered and resolves to the no-op
`Nowo\AuditKitBundle\Seal\NullAuditChain`: the chain is empty, `AuditChainReaderInterface::enabled()` is `false`,
verification (also of an anchor) is an empty successful run, `checkpoint()` only runs your delete and returns `null`,
redaction redacts nothing, `anchor()` returns an unsigned genesis anchor without storing it. Inject the ports without
nullables or service locators. No table, command, Messenger handler or schema listener is registered then.

`sealing.enabled` is read when the container is compiled; switch the chain at runtime with `sealing.active` (since
2.4.0, see [Runtime switch](#runtime-switch)).

**Nothing in the kit seals on its own:** no listener, subscriber or scheduler dispatches `SealAuditChainMessage`;
sealing only happens when the host dispatches that message (e.g. from a Scheduler recurring message) or runs
`nowo:audit-kit:seal` (e.g. from cron).

## Table of contents

- [How it works](#how-it-works)
- [Runtime switch](#runtime-switch)
- [Threat model](#threat-model)
- [Tables](#tables)
- [Canonical form v1](#canonical-form-v1)
- [Personal and plain fields](#personal-and-plain-fields)
- [Sealing](#sealing)
- [Verification](#verification)
- [Messenger](#messenger)
- [Checkpoints and pruning](#checkpoints-and-pruning)
- [Erasure (redaction)](#erasure-redaction)
- [Head anchors](#head-anchors)
- [Signing key](#signing-key)
  - [Production guard](#production-guard)
- [Public API](#public-api)
- [Concurrency and worker mode](#concurrency-and-worker-mode)

## How it works

One global chain per action log table. A sealer (`nowo:audit-kit:seal`, run it every minute from a scheduler or cron)
takes unsealed action log rows in id order under a lock and appends one entry per log row:

```
row_hash(n) = SHA-256( row_hash(n-1) ‖ canonical(entry n) )
```

Besides row entries the chain holds **checkpoint** entries (written before rows are pruned; they name exactly the
pruned rows) and **redaction** entries (written by erasure; they name exactly the redacted rows). Both are part of the
chain and signed with the configured key, so the side channels that let rows disappear or skip a check are themselves
tamper-evident.

Writers of the action log never wait for the chain: rows are sealed a little later. Editing, deleting or inserting a
sealed row breaks the chain from that row on, and `nowo:audit-kit:verify` names the first broken `chain_seq`.

## Runtime switch

Since 2.4.0. `sealing.enabled` stays the compile-time switch (tables, services, commands and handlers registered) and
must be a literal boolean: an env value there is a container error, because a compiled placeholder would always count
as `true`. `sealing.active` (default `true`) is the runtime switch and accepts an env value:

```yaml
nowo_audit_kit:
    sealing:
        enabled: true
        active: '%env(bool:AUDIT_SEAL_ACTIVE)%'

parameters:
    env(AUDIT_SEAL_ACTIVE): 'false'  # optional: your default when the variable is not set
```

`AUDIT_SEAL_ACTIVE` needs a default when it may be unset: without one, every service that injects a port (the purge
command included) fails to build with `EnvNotFoundException`. Since 2.4.0 the bundle defines
`env(AUDIT_SEAL_ACTIVE): 'true'` (the same default as `sealing.active`) unless your configuration defines that
parameter, as above. A variable with another name needs its own `env(...)` parameter, or
`'%env(default:my_param:bool:MY_VAR)%'`. A DB-backed env processor (house runtime settings) is read once per worker
process, like any env value here.

The ports resolve to `Nowo\AuditKitBundle\Seal\SwitchableAuditChain`, which asks the switch on **every call** (no
static state; the env value is resolved by the container when the service is built, so a FrankenPHP worker picks a
new value up when it restarts or its container is rebuilt). While `active` is false:

| Call | While inactive |
|------|----------------|
| `seal()`, `nowo:audit-kit:seal`, `SealAuditChainMessage` | nothing sealed: `SealRunResult` with `sealed` 0 (`headSeq` 0, genesis hash) |
| `verify()`, `verifyAnchor()`, `VerifyAuditChainMessage` | an empty successful run (`ok`, 0 rows); no event; logs the warning `audit.chain.inactive` |
| `anchor()` | an unsigned genesis anchor, not stored, no event; logs the warning `audit.chain.inactive` |
| `nowo:audit-kit:verify`, `verify --anchor=<file>`, `nowo:audit-kit:anchor` | print a warning ("Sealing is inactive … nothing was verified / anchored"), print no result or anchor, and **exit 3**; `--allow-inactive` keeps the warning and exits 0 (`anchor` then prints the genesis anchor) |
| `checkpoint()` with a delete (also `nowo:audit-kit:action-log:purge`) | **unchanged**: under the seal lock, runs the host delete and records exactly the sealed rows it removed in a signed checkpoint entry; nothing written (`null`) when it removed no sealed row |
| `checkpoint()` without a delete | nothing (returns `null`): an acknowledgement belongs to an active chain |
| `redact()`, `redactInvolving()` | **unchanged**: under the seal lock, mark the sealed rows (salt dropped) and append the signed redaction entry; nothing written when no sealed row matches |
| `AuditChainReaderInterface` | `enabled()` false; an empty chain (`head()` genesis, `unsealedCount()` 0, no seals, checkpoints or anchors) |

**Redaction rule.** Erasure of personal data cannot wait for the chain to come back, and a sealed row whose personal
fields were rewritten without a redaction entry would fail verification (`pii_digest_mismatch`), while its salt would
keep the digest brute-forceable. So redaction never switches off: it only touches rows that are **already sealed**
(rows not sealed yet need nothing, as when active: they are sealed later with their erased values) and writes its
entry only when it marked at least one row. That entry is a normal, signed chain entry, so once the chain is active
again verification passes for the redacted rows. The production guard applies to it as well, but only when it
would append an entry: an erasure that marks no sealed row never throws (see [Production guard](#production-guard)).

**Delete rule.** For the same reason a delete through `checkpoint()` (the purge command included) does not switch off
either: it takes the seal lock and records exactly the sealed rows it removed, as when active, and writes nothing when
it removed none (a chain that was never sealed costs nothing). So a web or worker fleet whose `active` differs from the
cron's (a rolling deploy, a different env) cannot delete a sealed row behind the sealer's back. Redaction and
deletes are therefore the calls that write to the chain while inactive.

**Switching back on.** Rows written while inactive have no seal row yet. Then, in this order:

1. `nowo:audit-kit:seal` (repeat until nothing is left): the rows written meanwhile are sealed in id order (they are
   all above the highest sealed id, so the look-back window does not matter). Until then a full `verify` may report
   them as `unsealed_row`.
2. `nowo:audit-kit:verify --from=1`. Deletes and erasures made through the ports while inactive are already recorded,
   so it passes. A `row_missing` now names a sealed row deleted **outside** the ports (by hand, by another tool, or by
   someone with write access to the database): treat it as a break, not as a by-product of the inactive period, and
   investigate it. Only when you know who removed each missing row and why, record them with a checkpoint without a
   delete (see [Checkpoints and pruning](#checkpoints-and-pruning)); that checkpoint approves **every** sealed row
   missing at that moment, so never run it as a routine step.

## Threat model

The chain detects changes made by someone with write access to the database who does **not** recompute every later
hash. Anyone can recompute SHA-256, so two things close the remaining gaps:

- **Head anchors** stored outside the database (e.g. next to the backups) and checked with `verifyAnchor()`: a
  rewritten, truncated or re-sealed history no longer matches the anchor's head hash and entry counts.
- **A signing key** (`sealing.signing`) — **required in production**: checkpoint and redaction entries, and anchors,
  carry a signature that a database writer cannot produce, and verification rejects an entry without a valid one
  (`entry_signature`). Without a key, a database writer who recomputes hashes can append a forged checkpoint or
  redaction entry that hides the deletion or redaction of **any earlier row**, and anchors do not notice (the rows
  before the anchor keep their hashes; only marks change). Every verification run without a key logs the warning
  `audit.chain.unsigned`.

## Tables

DBAL tables, named with `sealing.table_prefix` (default `nowo_audit_`). They are added to the schema generated from the
mapping of the action log's entity manager, so `doctrine:migrations:diff` creates them; build them yourself with
`Nowo\AuditKitBundle\Seal\SealSchema::addTo()` otherwise.

| Table | Columns |
|-------|---------|
| `<prefix>seal` | `chain_seq` bigint PK (1, 2, 3, … no gaps) · `kind` (`row`, `checkpoint`, `redaction`) · `action_log_id` bigint unique, `row` entries only (no foreign key) · `prev_hash` char 64 · `row_hash` char 64 · `row_salt` char 64 nullable · `pii_digest` char 64 nullable · `algo` (`v1`) · `sealed_at` · `redacted_at` nullable · `redacted_by` / `pruned_by` bigint nullable (the entry that names the row) · `entry_reason`, `entry_actor`, `entry_up_to`, `signature` (base64), `key_id` (checkpoint / redaction entries) |
| `<prefix>anchor` | `id` · `head_seq` · `head_hash` · `row_count` · `checkpoint_count` · `redaction_count` · `algo` · `created_at` · `signature` nullable (base64) · `key_id` · `signature_algorithm` |

Hashes and salts are lowercase hexadecimal. A seal row has no foreign key to its log row on purpose: a cascade would make
a delete invisible. Seal rows hold no personal data except the digest, and redaction removes its salt.

## Canonical form v1

`algo = v1`. Implemented by `Nowo\AuditKitBundle\Seal\CanonicalForm`.

**1. Normalise each value** (read from the database through the column's Doctrine type):

| Doctrine type | Normalised string |
|---------------|-------------------|
| null | the field is **left out** (absent and null are the same) |
| integer, smallint, bigint | decimal digits, `-` for negatives (`42`) |
| boolean | `1` or `0` |
| date / time / datetime (any variant) | `Y-m-d H:i:s.u` of the stored wall-clock value, no time zone (`2026-11-29 10:00:00.000000`); the offset of a `datetimetz` value is dropped |
| json | canonical JSON (below) |
| anything else | the database value as a string |
| to-one association | the join column value, as above |

**Canonical JSON:** every number whose text does not survive a PHP decode / encode round trip (integers beyond
`PHP_INT_MAX`, floats with more digits than a double keeps, `1.50`, `1e2`, `-0`) is first replaced by `{"$n":"<text>"}`,
so two different numbers never collide; then the value is decoded and re-encoded with object keys sorted (byte order)
at every level, lists in order, `JSON_UNESCAPED_SLASHES`, `JSON_UNESCAPED_UNICODE`, `JSON_PRESERVE_ZERO_FRACTION`. Edges:
`{}` and `[]` both give `[]`; duplicate object keys in a text-stored JSON keep the last value; object
keys `$n`, `$$n`, … of the data get one more `$`, so data never looks like a tagged number. Invalid JSON is hashed as
its raw text.

**2. Encode a map** of `name => value`: sort by name in byte order, drop null values, and concatenate
`<bytes of name>:<name><bytes of value>:<value>` for each entry. Example: `{"action": "login", "scope": null}` →
`6:action5:login`.

**3. Row entries.** `pii_digest = hex(HMAC-SHA-256(key = 32 random salt bytes, message = encode(personal map)))`;
`row_salt` stores the salt as 64 hex characters (both null with no personal field configured). The canonical row is
`encode(plain map ∪ keys entries ∪ {"@algo": "v1", "@seq": chain_seq, "@id": action log id, "@pii": pii_digest})`
(names are the configured property names). A keys entry is named `<field>#keys` and holds the canonical JSON list of
the sorted top-level keys of that JSON field (left out when the field is null, empty or a list).

**4. Checkpoint and redaction entries.** The canonical entry is `encode({"@algo": "v1", "@kind": kind, "@seq":
chain_seq, "@at": sealed_at as Y-m-d H:i:s UTC, "@reason", "@actor", "@up_to", "@pruned_count", "@pruned",
"@redacted_count", "@redacted"})`, nulls left out. `@pruned` / `@redacted` are set digests of the rows whose
`pruned_by` / `redacted_by` is this entry: `hex(SHA-256("<seq>\n" for each chain_seq, ascending))` (the digest of the
empty string for none). The `signature` is the key's signature of the entry's `row_hash` (64 hex characters).

**5. Hash** = `hex(SHA-256(prev_hash ‖ canonical))` where `prev_hash` is the 64 hex characters of the previous entry's
`row_hash`. **Genesis:** the `prev_hash` of `chain_seq` 1 is 64 zeros.

Changing a field list never changes older hashes when the new column is null on older rows (nulls are left out);
removing a field from a list, or moving it between lists, breaks verification of the rows sealed before.

## Personal and plain fields

`sealing.fields` lists **property names** of your action log entity (fields or to-one associations). The id is always
sealed. A configured name the entity does not map fails at first use, unless it is one of the shipped defaults (so one
list fits `AbstractActionLog` and `AbstractIdActionLog` subclasses).

| List | Default | Meaning |
|------|---------|---------|
| `plain` | `action`, `scope`, `correlationId`, `causedBy`, `createdAt` | hashed as they are; must never be rewritten |
| `keys` | `changes` | top-level keys hashed as plain (`changes#keys`: which fields changed) |
| `personal` | `actor`, `actorId`, `subject`, `subjectId`, `ipAddress`, `context`, `changes` | hashed only through `pii_digest` |

Actor and subject are personal because their columns are `ON DELETE SET NULL`: deleting a user rewrites the rows. Call
`AuditRedactorInterface::redactInvolving($userId)` before deleting a user, or verification reports
`pii_digest_mismatch` for those rows.

## Sealing

`nowo:audit-kit:seal [--limit=<n>]` or `AuditSealerInterface::seal()` (Messenger: dispatch `SealAuditChainMessage`).

- One run at a time: the run takes the seal lock without waiting; a busy lock returns at once
  (`SealRunResult::$locked`, exit code 0).
- Candidates: log rows without a seal row, with an id above `sealing.start_after_id` (null: every row, so rows written
  before 2.3 are sealed first, oldest id first) and above *highest sealed id − `lookback_ids`*, older than
  `settle_seconds` — or dated further in the future than `unsealed_grace_seconds` (sealed at once instead of waiting
  forever) — in id order. Rows committed late (out of id order) inside the look-back window are still sealed; their
  chain position is the seal order.
- Each batch (`batch_size`, default 500) runs in one transaction: the candidate ids, a locking re-read of those rows
  (`SELECT … FOR UPDATE SKIP LOCKED` on PostgreSQL, MySQL 8 and MariaDB 10.6+; `FOR UPDATE` on older MySQL /
  MariaDB; none on SQLite), then one multi-row INSERT. A row that another transaction holds — typically an eraser
  rewriting its personal fields — is skipped and sealed by a later run with its new values, never with the old ones.
  10 000 rows seal in well under 10 s.

## Verification

`nowo:audit-kit:verify [--from=<seq>] [--limit=<n>]` or `AuditChainVerifierInterface::verify()` (Messenger:
`VerifyAuditChainMessage`). Exit code 1 and the first broken `chain_seq` on a break, 3 while the chain is inactive
(`sealing.active` false: nothing was verified; `--allow-inactive` exits 0 with the warning), 2 for invalid options or an
unreadable anchor file, 0 otherwise. Key monitoring on "exit 0", not on "exit not 1".

By default it starts at the latest checkpoint entry (FR-033); `--from=1` (`verify(fromSeq: 1)`) walks the whole chain
from genesis. **The nightly run must use `--from=1` / `verify(fromSeq: 1)`**: a default run does not look at rows
before the latest checkpoint. Keyset batches of `verify_batch_size` entries joined to their log rows keep memory
constant whatever the length; about 1 000 000 rows take a few minutes (10 000 rows verify in well under a second in the
test suite). The upper bound is the head when the run starts. For each entry, in this order:

| Check | Reason |
|-------|--------|
| `chain_seq` = previous + 1 | `seq_gap` |
| `prev_hash` = previous `row_hash` | `prev_hash_mismatch` |
| row: log row exists, or `pruned_by` points to a **checkpoint** entry after the row, written on a head that included it, and inside this run's range | `row_missing` |
| row: `redacted_at` set only when `redacted_by` points to a **redaction** entry after the row and inside this run's range, and no salt is left | `redaction_unrecorded` |
| row, not redacted: HMAC of the personal fields with `row_salt` = `pii_digest` | `pii_digest_mismatch` |
| recomputed hash = stored (for checkpoint / redaction entries: from their fields and the digests of the rows they name) | `row_hash_mismatch` |
| checkpoint / redaction entry, with a key configured: valid signature | `entry_signature` |

A full run (no `--limit`) then looks for log rows that should have been sealed by now and have none: an id above
`start_after_id` and either at or below *highest sealed id − `lookback_ids`*, or `created_at` older than
`settle_seconds + unsealed_grace_seconds`, or dated further in the future than `unsealed_grace_seconds`, or with no
`created_at` at all (the sealer seals such rows at once). The lowest such
id is reported as `unsealed_row` (`chainSeq` 0, `actionLogId` the row).

A mark (`pruned_by` / `redacted_by`) excuses a row only through the signed entry it points to: that entry must have the
right kind, and its digest of all the marks pointing to it is recomputed when the run reaches it, so a mark added to or
moved onto another row fails that entry with `row_hash_mismatch`. A mark pointing to a row entry, to an entry of the
other kind, before the row, or beyond the run's upper bound (`--limit`) excuses nothing: a limited run reports a pruned
row whose checkpoint lies outside its range as `row_missing`.

The result is a `VerificationResult` (`ok`, `checkedFrom`, `checkedTo`, `rowsChecked`, `headSeq`, `headHash`,
`firstBroken {chainSeq, actionLogId, reason}`, `startedAt`, `finishedAt`, `toArray()`). Every run dispatches
`AuditChainVerifiedEvent`; a break also dispatches `AuditChainBrokenEvent` (PSR-14 dispatcher).

## Messenger

Since 2.3 (policy documented in 2.4.0, REQ-MSG-001). With symfony/messenger installed the extension registers two
handlers (tag `messenger.message_handler`; the classes also carry `#[AsMessageHandler]`):

| Message | Handler | Returns |
|---------|---------|---------|
| `SealAuditChainMessage(?int $limit)` | `SealAuditChainHandler` → `AuditSealerInterface::seal()` | `SealRunResult` |
| `VerifyAuditChainMessage(?int $fromSeq, ?int $limit)` | `VerifyAuditChainHandler` → `AuditChainVerifierInterface::verify()` | `VerificationResult` |

- **Transport.** The kit routes nothing: both messages are handled **synchronously** unless you route them
  (`framework.messenger.routing`). Routing them to an async transport is fine (e.g. a Scheduler recurring message every
  minute for the sealer, nightly for `VerifyAuditChainMessage(fromSeq: 1)`); the handler's result is then only
  available through the events (`AuditChainVerifiedEvent`, `AuditChainBrokenEvent`) and the logs.
- **Serialization.** Both messages are `final readonly` with nullable integers only; the default PHP or Symfony
  Serializer transport serializer handles them, no payload is personal data.
- **Retries.** A transient failure (database, connection) is retried by the transport's retry strategy, which is safe:
  - the sealer resumes where the chain stands (each batch is one transaction; a batch rolled back seals nothing, and a
    busy seal lock returns `locked` at once, without an exception);
  - verification only reads.

  `SealNotReadyException` (misconfiguration: unsigned chain in production, a `sealing.active` value that is not a
  boolean) implements Messenger's `UnrecoverableExceptionInterface`: it is **not** retried.
- **Failure transport.** A message that exhausts its retries, or fails with `SealNotReadyException`, goes to the
  transport's failure transport when one is configured (`framework.messenger.failure_transport`), otherwise it is
  dropped after the retries. Messenger logs every handler failure (message class, exception) on its own channel; the
  kit's handlers add no log of their own and never log message payloads. Fix the cause, then
  `messenger:failed:retry`; the next scheduled message does the same work anyway.
- **Idempotency.** Both handlers can run twice: a second seal run seals only what is still unsealed, a second
  verification reports the same result (REQ-RUNTIME-003).

## Checkpoints and pruning

`AuditCheckpointWriterInterface::checkpoint(string $reason, int|string|null $actor = null, ?callable $delete = null)`
takes the seal lock (waiting up to `lock_wait_seconds`, then `SealLockedException`, `CONFLICT_001`), then:

1. notes the sealed rows whose log row is already missing (they were **not** removed by this delete);
2. runs `$delete($keepAlive)` while holding the lock — call `$keepAlive()` between batches of a long delete, it
   refreshes the lock (`lock_ttl`);
3. checks the lock is still held — also on every `$keepAlive()` call — otherwise `SealLockedException` `CONFLICT_002`
   (the purge command exits 75): the rows may be deleted but are not recorded. Run `nowo:audit-kit:verify --from=1`
   **first** and check that the only missing rows are the ones this delete removed, then record them with a checkpoint
   without a delete (it approves every row missing at that moment);
4. in one transaction, marks exactly the sealed rows the delete removed (`pruned_by` = the new entry) and appends the
   checkpoint entry (signed), or writes nothing when no sealed row was removed (returns `null`).

Without `$delete` the checkpoint names **every** sealed row whose log row is missing now: an explicit acknowledgement,
recorded with its actor and reason (e.g. after an operator removed rows by hand). Run `verify --from=1` before it and
make sure every missing row it would approve was removed on purpose. The returned `AuditCheckpoint` has
`chainSeq`, `upToSeq` (the head it was written on), `headHash`, `prunedCount`, `reason`, `actor`, `createdAt`.

`nowo:audit-kit:action-log:purge` does this itself (reason `retention_purge`, keep-alive between its batches). Every
other code path that deletes action log rows must go through `checkpoint()`:

```php
$checkpoints->checkpoint('project_history_clear', $user->getId(), static fn (callable $keepAlive): int => $repository->deleteForScope($project->getUuid()));
```

## Erasure (redaction)

`AuditRedactorInterface::redact(list<int> $actionLogIds)`: rewrite the personal fields first (DQL / DBAL update), then
name the rows. Under the seal lock (waiting up to `lock_wait_seconds`, then `SealLockedException`, `CONFLICT_001`,
nothing written), in one transaction, the kit sets `row_salt = NULL`, `redacted_at` and `redacted_by` (batches of 500)
and appends one redaction entry naming the rows. Verification then trusts the stored `pii_digest` of those rows; without
the salt the digest can no longer be brute-forced back to an e-mail or an IP. `redactInvolving($userId)` does the same
for every sealed row whose actor or subject is that user. Rows not sealed yet need nothing. Redaction trades the
verifiability of a row's personal fields for its erasure; the plain and keys fields stay verified, so erase only
personal fields.

Rewrite the fields and call `redact()` in **one transaction**: in between, a verification run reports
`pii_digest_mismatch` for those rows. Together with the sealer's locking read the lock closes the race where a batch
read before the rewrite would be committed after the redaction with the old values' digest and a salt.

## Head anchors

`AuditChainAnchorInterface::anchor(bool $force = false)` (command `nowo:audit-kit:anchor [--force]`, run it daily)
(exit 3 and no anchor while the chain is inactive, see [Runtime switch](#runtime-switch)) always describes the
**current** head: `{algo, headSeq, headHash, rowCount, checkpointCount, redactionCount, createdAt,
signature, keyId, signatureAlgorithm}` (counts are the entries of each kind up to the head). It is stored, logged as
`audit.chain.head` and dispatched as `AuditChainAnchoredEvent`. Without `--force` a stored anchor of today is returned
instead only when it is not dated in the future, describes that same head and counts, and its signature verifies;
otherwise a fresh one is written. The bundle uploads nothing — store `toArray()` (JSON) where the database administrator
cannot rewrite it.

`AuditChainVerifierInterface::verifyAnchor(ChainAnchor)` (or `nowo:audit-kit:verify --anchor=<file>` with that JSON;
`ChainAnchor::fromArray()` reads it) checks a stored anchor against the chain: the signature with the configured key
(`anchor_signature`; also when the anchor is signed and no key is configured, or a key is configured and the anchor is
unsigned), a head at least as long (`head_regressed`), and the `row_hash` at `headSeq` and the entry counts up to it
(`anchor_mismatch`). A truncated, rewritten or re-sealed history fails here even when `verify` alone looks consistent.

`ChainAnchor::payload()` is the signed message (canonical JSON of algo, checkpointCount, createdAt, headHash, headSeq,
keyId, redactionCount, rowCount).

## Signing key

`sealing.signing`: `hmac-sha256` (shared secret ≥ 32 bytes), `ed25519` (ext-sodium; base64 of the 64-byte secret key,
whose public half must match its seed, or of the 32-byte seed; an auditor checks anchors with
`Ed25519SealKeyProvider::verifyWithPublicKey()` and the public key alone), or your own `AuditSealKeyProviderInterface`
(`sign()` / `verify()`). The key signs anchors and checkpoint / redaction entries. Both shipped providers hide the
secret from `var_dump()` / debuggers (`__debugInfo()`).

Rotating the key: entries and anchors signed with the old key no longer verify with the new one. Keep the old key
available to your own provider's `verify()` (match on `keyId`), or verify history before rotating.

### Production guard

Since 2.4.0. With `signing.algorithm: none` (and no `signing.service`) and `kernel.debug` false, the calls below throw
`Nowo\AuditKitBundle\Seal\SealNotReadyException` (a `LogicException`; with symfony/messenger installed it also
implements Messenger's `UnrecoverableExceptionInterface`, so a failed message is not retried; nothing written) with an
explanation of how to configure a key:

- while the chain is active, every call that writes or verifies chain entries, **before** it does anything: `seal()`,
  `verify()`, `verifyAnchor()`, `anchor()` and `checkpoint()` (before the host delete runs);
- `redact()` / `redactInvolving()`, active or not, **only when** the redaction would append an entry (at least one
  sealed row to mark). The check runs inside the redaction transaction, so a refused redaction rolls its marks back.
  An erasure that marks no sealed row (an empty seal table, rows not sealed yet) never throws;
- `checkpoint()` with a delete while inactive, **before** the delete runs, only when a sealed row is still in the action
  log (since 2.4.1; the delete could remove it, and it is opaque, so any such row counts). When every sealed row is
  already gone from the log, or the seal table is empty, the delete runs and nothing is written.

The commands, the Messenger handlers and the purge command fail with it too. The reader never throws, and an inactive
chain's no-op calls do not either. Switching the chain off (`sealing.active: false`) is **not** a way out: erasure and
deletes stay guarded whenever they could write a chain entry or remove a sealed row. The ways out are a key, a `signing.service`, or `sealing.signing.allow_unsigned: true`, which keeps the 2.3.0
behaviour (every verification run logs `audit.chain.unsigned`). With `kernel.debug` true (dev, test) nothing changes.

The inputs of the guard (`signing`, `allow_unsigned`, `kernel.debug`) are fixed when the container is compiled, but
the guard only fires on first use, which may be the nightly purge or seal run. Catch it at deploy time: run
`bin/console nowo:audit-kit:verify --limit=1` in the deploy smoke test with the production env. It fails with
`SealNotReadyException` when the guard would refuse, and exits 3 when the chain is inactive.

## Public API

| Port (service id = interface) | Use |
|------|-----|
| `AuditSealerInterface::seal(?int $limit)` → `SealRunResult` | seal pending rows |
| `AuditChainVerifierInterface::verify(?int $fromSeq, ?int $limit, ?callable $progress)` → `VerificationResult` | verify |
| `AuditChainVerifierInterface::verifyAnchor(ChainAnchor $anchor)` → `VerificationResult` | check a stored anchor |
| `AuditCheckpointWriterInterface::checkpoint($reason, $actor, $delete)` → `?AuditCheckpoint` | before deleting rows (null when no sealed row was removed) |
| `AuditRedactorInterface::redact(array $ids)` / `redactInvolving($userId)` → `int` | erasure |
| `AuditChainReaderInterface` | `enabled()`, `head()`, `unsealedCount()`, `sealOf($id)`, `latestCheckpoint()`, `checkpoints($limit)`, `latestAnchor()` |
| `AuditChainAnchorInterface::anchor(bool $force)` → `ChainAnchor` | daily anchor |
| `AuditSealKeyProviderInterface` | host signing port (`keyId()`, `algorithm()`, `sign()`, `verify()`) |

Commands: `nowo:audit-kit:seal`, `nowo:audit-kit:verify [--from] [--limit] [--anchor] [--allow-inactive]`,
`nowo:audit-kit:anchor [--force] [--allow-inactive]`. Exit codes: 0 success, 1 broken chain (verify), 2 invalid input
(verify), 3 chain inactive (verify, anchor), 75 lock conflict (seal, purge).
Messages: `SealAuditChainMessage`, `VerifyAuditChainMessage` (handlers registered when symfony/messenger is installed).
Events: `AuditChainVerifiedEvent`, `AuditChainBrokenEvent`, `AuditChainAnchoredEvent`.

## Concurrency and worker mode

- **One lock key** (`sealing.lock_key`, default `nowo_audit_kit.seal.<table_prefix>`) from one factory
  (`sealing.lock_factory`, default `lock.factory`) is used by `seal()`, `checkpoint()`, `redact()` and
  `redactInvolving()`, active or not (`checkpoint()` without a delete is a no-op while inactive). The sealer never waits for it; the other three wait up to `lock_wait_seconds`. Use a store shared
  by every server (e.g. Redis) in production; flock or an in-memory store is enough for tests. Size `lock_ttl` for
  your longest delete, or call the checkpoint keep-alive.
- `chain_seq` is the primary key and `action_log_id` is unique, so two writers that do not share a lock store cannot
  both commit the same position: the second batch rolls back and the command exits 75 (`CONFLICT_001`, nothing written
  by that batch; earlier batches of the run stay, `CONFLICT_002`).
- On MySQL < 8 / MariaDB < 10.6 (`FOR UPDATE` without `SKIP LOCKED`) a sealer waiting on an eraser's row lock and the
  eraser's `redact()` waiting on the seal lock resolve by timeouts: `redact()` fails with `CONFLICT_001` after
  `lock_wait_seconds`; retry it.
- The services never clear, close or reset an entity manager; they use the DBAL connection of the action log's entity
  manager. Run inside a host transaction, their writes commit with it.
- No request state is kept in the services (FrankenPHP worker mode without kernel reset). The runtime switch is
  evaluated on every call from the injected value; nothing is cached in static state.
