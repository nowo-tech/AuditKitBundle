# Tamper-evident action log (hash chain)

Since 2.3.0. Opt-in (`nowo_audit_kit.sealing.enabled: true`, needs `action_log.entity_class` and `symfony/lock`).

While `sealing.enabled` is `false` every port below is still registered and resolves to the no-op
`Nowo\AuditKitBundle\Seal\NullAuditChain`: the chain is empty, `AuditChainReaderInterface::enabled()` is `false`,
verification is an empty successful run, `checkpoint()` only runs your delete and returns `null`, redaction redacts
nothing, `anchor()` returns an unsigned genesis anchor without storing it. Inject the ports without nullables or
service locators. No table, command, Messenger handler or schema listener is registered then.

## Table of contents

- [How it works](#how-it-works)
- [Tables](#tables)
- [Canonical form v1](#canonical-form-v1)
- [Personal and plain fields](#personal-and-plain-fields)
- [Sealing](#sealing)
- [Verification](#verification)
- [Checkpoints and pruning](#checkpoints-and-pruning)
- [Erasure (redaction)](#erasure-redaction)
- [Head anchors](#head-anchors)
- [Public API](#public-api)
- [Concurrency and worker mode](#concurrency-and-worker-mode)

## How it works

One global chain per action log table. A sealer (`nowo:audit-kit:seal`, run it every minute from a scheduler or cron)
takes unsealed action log rows in id order under a lock and writes one seal row per log row:

```
row_hash(n) = SHA-256( row_hash(n-1) ‖ canonical(row n) )
```

Writers of the action log never wait for the chain: rows are sealed a little later. Editing, deleting or inserting a
sealed row breaks the chain from that row on, and `nowo:audit-kit:verify` names the first broken `chain_seq`.

The chain proves that nobody changed the rows **without also recomputing every later hash**. Someone who can write the
whole database can do that; the daily head anchor, stored outside the database by the host, closes that gap.

## Tables

DBAL tables, named with `sealing.table_prefix` (default `nowo_audit_`). They are added to the schema generated from the
mapping of the action log's entity manager, so `doctrine:migrations:diff` creates them; build them yourself with
`Nowo\AuditKitBundle\Seal\SealSchema::addTo()` otherwise.

| Table | Columns |
|-------|---------|
| `<prefix>seal` | `chain_seq` bigint PK (1, 2, 3, … no gaps) · `action_log_id` bigint unique (no foreign key) · `prev_hash` char 64 · `row_hash` char 64 · `row_salt` char 64 nullable · `pii_digest` char 64 nullable · `algo` string 8 (`v1`) · `sealed_at` · `redacted_at` nullable |
| `<prefix>checkpoint` | `id` · `up_to_seq` bigint · `head_hash` char 64 · `row_count` bigint · `reason` string 64 · `actor` string 191 nullable · `created_at` |
| `<prefix>anchor` | `id` · `head_seq` · `head_hash` · `row_count` · `algo` · `created_at` · `signature` text nullable (base64) · `key_id` nullable · `signature_algorithm` nullable |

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
| date / time / datetime (any variant) | `Y-m-d H:i:s.u` of the stored wall-clock value, no time zone (`2026-11-29 10:00:00.000000`) |
| json (and simple_array / array of JSON) | canonical JSON: object keys sorted (byte order) at every level, lists in order, `JSON_UNESCAPED_SLASHES`, `JSON_UNESCAPED_UNICODE`, `JSON_PRESERVE_ZERO_FRACTION`; `{}` and `[]` both give `[]` |
| anything else | the database value as a string |
| to-one association | the join column value, as above |

**2. Encode a map** of `name => value` (names are the configured property names, not column names): sort by name in
byte order, drop null values, and concatenate `<bytes of name>:<name><bytes of value>:<value>` for each entry. Example:
`{"action": "login", "scope": null}` → `6:action5:login`.

**3. Personal digest.** `pii_digest = hex(HMAC-SHA-256(key = 32 random salt bytes, message = encode(personal map)))`.
`row_salt` stores the salt as 64 hex characters. With no personal field configured, both are null.

**4. Canonical row** = `encode(plain map ∪ keys entries ∪ {"@algo": "v1", "@seq": chain_seq, "@id": action log id,
"@pii": pii_digest})`. A keys entry is named `<field>#keys` and holds the canonical JSON list of the sorted top-level
keys of that JSON field (left out when the field is null, empty or a list).

**5. Row hash** = `hex(SHA-256(prev_hash ‖ canonical row))` where `prev_hash` is the 64 hex characters of the previous
row's `row_hash`. **Genesis:** the `prev_hash` of `chain_seq` 1 is 64 zeros.

Changing a field list never changes older hashes when the new column is null on older rows (nulls are left out);
removing a field from a list, or moving it between lists, breaks verification of the rows sealed before: write a
checkpoint first (`AuditCheckpointWriterInterface::checkpoint('field_change')`).

## Personal and plain fields

`sealing.fields` lists **property names** of your action log entity (fields or to-one associations; names it does not
map are ignored, so one list fits `AbstractActionLog` and `AbstractIdActionLog` subclasses and your own extra columns).
The id is always sealed.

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
  `settle_seconds`, in id order. Rows committed late (out of id order) inside the look-back window are still sealed;
  their chain position is the seal order.
- Each batch (`batch_size`, default 500) runs in one transaction: the candidate ids, a locking re-read of those rows
  (`SELECT … FOR UPDATE SKIP LOCKED` on PostgreSQL, MySQL 8 and MariaDB 10.6+; `FOR UPDATE` on older MySQL /
  MariaDB; none on SQLite), then one multi-row INSERT. A row that another transaction holds — typically an eraser
  rewriting its personal fields — is skipped and sealed by a later run with its new values, never with the old ones.
  10 000 rows seal in well under 10 s.

## Verification

`nowo:audit-kit:verify [--from=<seq>] [--limit=<n>]` or `AuditChainVerifierInterface::verify()` (Messenger:
`VerifyAuditChainMessage`). Exit code 1 and the first broken `chain_seq` on a break, 0 otherwise.

Starts after the latest checkpoint (its `head_hash` is the expected `prev_hash`), or at `--from`. `--from=1`
(`verify(fromSeq: 1)`) walks the whole chain from genesis: log rows missing up to the latest checkpoint are accepted
(they were pruned under a checkpoint), anything else is checked. Reads keyset batches of `verify_batch_size` seal rows
joined to their log rows, so memory stays constant whatever the length; about 1 000 000 rows take a few minutes
(10 000 rows verify in well under a second in the test suite). The upper bound is the head when the run starts. For
each row, in this order:

| Check | Reason |
|-------|--------|
| `chain_seq` = previous + 1 | `seq_gap` |
| `prev_hash` = previous `row_hash` | `prev_hash_mismatch` |
| log row exists (a missing row up to the latest checkpoint is accepted) | `row_missing` |
| not redacted: HMAC of the personal fields with `row_salt` = `pii_digest` | `pii_digest_mismatch` |
| recomputed `row_hash` = stored | `row_hash_mismatch` |

The result is a `VerificationResult` (`ok`, `checkedFrom`, `checkedTo`, `rowsChecked`, `headSeq`, `headHash`,
`firstBroken {chainSeq, actionLogId, reason}`, `startedAt`, `finishedAt`, `toArray()`). Every run dispatches
`AuditChainVerifiedEvent`; a break also dispatches `AuditChainBrokenEvent` (PSR-14 dispatcher).

## Checkpoints and pruning

`AuditCheckpointWriterInterface::checkpoint(string $reason, int|string|null $actor = null, ?callable $delete = null)`
takes the seal lock (waiting up to `lock_wait_seconds`, then `SealLockedException`, `CONFLICT_001`), writes a checkpoint
at the current head, runs `$delete` while still holding the lock, then releases it. No row can be sealed between the
checkpoint and the delete. Verification starts after the latest checkpoint and accepts missing log rows up to it.

`$delete` returns the number of rows it deleted: `0` removes the checkpoint again and `checkpoint()` returns `null`, so
a nightly purge that finds nothing to delete does not move the verification start. Without `$delete` (or when it
returns anything but an int) the checkpoint stays.

`nowo:audit-kit:action-log:purge` does this itself (reason `retention_purge`). Every other code path that deletes action
log rows must go through `checkpoint()`:

```php
$checkpoints->checkpoint('project_history_clear', $user->getId(), static fn (): int => $repository->deleteForScope($project->getUuid()));
```

## Erasure (redaction)

`AuditRedactorInterface::redact(list<int> $actionLogIds)`: rewrite the personal fields first (DQL / DBAL update), then
name the rows. The kit sets `row_salt = NULL` and `redacted_at` in one statement per batch of 500, holding the seal lock
(waiting up to `lock_wait_seconds`, then `SealLockedException`, `CONFLICT_001`, nothing written). Together with the
sealer's locking read this closes the race where a batch read before the rewrite would be committed after the
redaction with the old values' digest and a salt. Verification then trusts the
stored `pii_digest` of redacted rows; without the salt the digest can no longer be brute-forced back to an e-mail or
an IP. `redactInvolving($userId)` redacts every sealed row whose actor or subject is that user. Rows not sealed yet need
nothing.

Plain and keys fields must stay as they are: erase only personal fields.

## Head anchors

`AuditChainAnchorInterface::anchor(bool $force = false)` (command `nowo:audit-kit:anchor [--force]`, run it daily):
returns today's anchor (UTC) or writes a new one with the current head, logs `audit.chain.head` (info, with
`head_seq`, `head_hash`, `row_count`) and dispatches `AuditChainAnchoredEvent`. The `ChainAnchor` is data:
`{algo, headSeq, headHash, rowCount, createdAt, signature, keyId, signatureAlgorithm}`; the bundle uploads nothing —
store `toArray()` (JSON) somewhere the database administrator cannot rewrite.

`ChainAnchor::payload()` is the signed message (canonical JSON of algo, createdAt, headHash, headSeq, keyId, rowCount).
Signing (`sealing.signing`): `hmac-sha256` (shared secret ≥ 32 bytes), `ed25519` (ext-sodium; check with
`Ed25519SealKeyProvider::verifyWithPublicKey()` and the public key, without the secret), or your own
`AuditSealKeyProviderInterface` service.

## Public API

| Port (service id = interface) | Use |
|------|-----|
| `AuditSealerInterface::seal(?int $limit)` → `SealRunResult` | seal pending rows |
| `AuditChainVerifierInterface::verify(?int $fromSeq, ?int $limit, ?callable $progress)` → `VerificationResult` | verify |
| `AuditCheckpointWriterInterface::checkpoint($reason, $actor, $delete)` → `?AuditCheckpoint` | before deleting rows (null when nothing was deleted) |
| `AuditRedactorInterface::redact(array $ids)` / `redactInvolving($userId)` → `int` | erasure |
| `AuditChainReaderInterface` | `enabled()`, `head()`, `unsealedCount()`, `sealOf($id)`, `latestCheckpoint()`, `checkpoints($limit)`, `latestAnchor()` |
| `AuditChainAnchorInterface::anchor(bool $force)` → `ChainAnchor` | daily anchor |
| `AuditSealKeyProviderInterface` | host signing port |

Commands: `nowo:audit-kit:seal`, `nowo:audit-kit:verify`, `nowo:audit-kit:anchor`. Messages: `SealAuditChainMessage`,
`VerifyAuditChainMessage` (handlers registered when symfony/messenger is installed). Events:
`AuditChainVerifiedEvent`, `AuditChainBrokenEvent`, `AuditChainAnchoredEvent`.

## Concurrency and worker mode

- **One lock key** (`sealing.lock_key`, default `nowo_audit_kit.seal.<table_prefix>`) from one factory
  (`sealing.lock_factory`, default `lock.factory`) is used by `seal()`, `checkpoint()`, `redact()` and
  `redactInvolving()`. The sealer never waits for it; the other three wait up to `lock_wait_seconds`. Use a store shared
  by every server (e.g. Redis) in production; flock or an in-memory store is enough for tests. `chain_seq` is the primary key and
  `action_log_id` is unique, so two sealers that do not share a lock store cannot both commit the same position: the
  second batch rolls back and the command exits 75 (`CONFLICT_001`, nothing written by that batch; earlier batches of
  the run stay, `CONFLICT_002`).
- The services never clear, close or reset an entity manager; they use the DBAL connection of the action log's entity
  manager. Run inside a host transaction, their writes commit with it.
- No request state is kept in the services (FrankenPHP worker mode without kernel reset).
