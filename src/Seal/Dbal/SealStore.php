<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\BooleanType;
use Doctrine\DBAL\Types\JsonType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use JsonException;
use Nowo\AuditKitBundle\Seal\AuditCheckpoint;
use Nowo\AuditKitBundle\Seal\AuditSealKeyProviderInterface;
use Nowo\AuditKitBundle\Seal\CanonicalForm;
use Nowo\AuditKitBundle\Seal\ChainAnchor;
use Nowo\AuditKitBundle\Seal\ChainHead;
use Nowo\AuditKitBundle\Seal\SealAlgorithm;
use Nowo\AuditKitBundle\Seal\SealFieldMap;
use Nowo\AuditKitBundle\Seal\SealSchema;
use Psr\Clock\ClockInterface;

use function base64_encode;
use function count;
use function hash_final;
use function hash_init;
use function hash_update;
use function in_array;
use function is_bool;
use function is_resource;
use function is_string;
use function json_decode;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function stream_get_contents;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * Since 2.3: shared DBAL access of the chain services (table resolution from the action log mapping, value
 * normalisation, head / checkpoint / anchor rows). Stateless: everything is resolved on each call.
 *
 * @internal
 *
 * @since 2.3.0
 */
final readonly class SealStore
{
    /** Time zone of every timestamp the chain stores. */
    public const TIME_ZONE = 'UTC';

    /** Field names that may be missing from a mapping (the shipped defaults cover both action log base classes). */
    public const KNOWN_FIELDS = [...SealFieldMap::DEFAULT_PLAIN, ...SealFieldMap::DEFAULT_KEYS, ...SealFieldMap::DEFAULT_PERSONAL];

    /** Format of the `@at` field of an entry (the stored `sealed_at`, whole seconds, UTC). */
    public const ENTRY_TIME_FORMAT = 'Y-m-d H:i:s';

    /** Marked seal rows read per batch while a set digest is computed. */
    public const DIGEST_BATCH = 5000;

    /**
     * @param class-string $entityClass
     */
    public function __construct(
        private ManagerRegistry $registry,
        private string $entityClass,
        private SealSchema $schema,
        private SealFieldMap $fields = new SealFieldMap(),
        private ?ClockInterface $clock = null,
    ) {
    }

    public function schema(): SealSchema
    {
        return $this->schema;
    }

    /** Resolves the action log table, its id / created_at / actor / subject columns and the sealed fields. */
    public function table(): ActionLogTable
    {
        $manager = $this->registry->getManagerForClass($this->entityClass);
        if (!$manager instanceof EntityManagerInterface) {
            throw new InvalidArgumentException(sprintf('No Doctrine ORM entity manager maps the action log class "%s".', $this->entityClass));
        }

        $metadata   = $manager->getClassMetadata($this->entityClass);
        $connection = $manager->getConnection();
        $platform   = $connection->getDatabasePlatform();
        $quotes     = $manager->getConfiguration()->getQuoteStrategy();
        $idField    = $metadata->getSingleIdentifierFieldName();

        $column = static function (string $name) use ($metadata, $quotes, $platform): ?array {
            if ($metadata->hasField($name)) {
                $type = $metadata->getTypeOfField($name);

                return [$quotes->getColumnName($name, $metadata, $platform), $type === null ? null : Type::getType($type)];
            }

            if ($metadata->hasAssociation($name) && $metadata->isSingleValuedAssociation($name)) {
                $joinColumn = $metadata->getSingleAssociationJoinColumnName($name);

                return [str_starts_with($joinColumn, '`') ? $platform->quoteSingleIdentifier(substr($joinColumn, 1, -1)) : $joinColumn, null];
            }

            return null;
        };

        $specs = [];
        foreach (['plain' => $this->fields->plain, 'keys' => $this->fields->keys, 'personal' => $this->fields->personal] as $kind => $names) {
            foreach ($names as $name) {
                if ($name === $idField) {
                    continue;
                }

                $resolved = $column($name);
                if ($resolved === null) {
                    if (!in_array($name, self::KNOWN_FIELDS, true)) {
                        throw new InvalidArgumentException(sprintf('"nowo_audit_kit.sealing.fields.%s" names "%s", which "%s" does not map (a field or a to-one association).', $kind, $name, $this->entityClass));
                    }

                    continue;
                }

                $specs[] = new SealedField($name, $resolved[0], $kind, $resolved[1]);
            }
        }

        $createdAt = $column('createdAt');
        $actor     = $column('actor') ?? $column('actorId');
        $subject   = $column('subject') ?? $column('subjectId');

        return new ActionLogTable(
            $connection,
            $platform,
            $quotes->getTableName($metadata, $platform),
            $quotes->getColumnName($idField, $metadata, $platform),
            $createdAt[0] ?? null,
            $actor[0] ?? null,
            $subject[0] ?? null,
            $specs,
        );
    }

    /** The application clock, in its own time zone. */
    public function clockNow(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock?->now() ?? new DateTimeImmutable());
    }

    /** Now in UTC, whole seconds (the chain's own timestamps). */
    public function now(): DateTimeImmutable
    {
        $now = $this->clock?->now() ?? new DateTimeImmutable();

        return (new DateTimeImmutable('@' . $now->getTimestamp()))->setTimezone(new DateTimeZone(self::TIME_ZONE));
    }

    /** Stored timestamp (UTC wall clock) as a value for a `datetime_immutable` parameter of the connection. */
    public static function timestampParameter(DateTimeImmutable $at, AbstractPlatform $platform): string
    {
        return $at->setTimezone(new DateTimeZone(self::TIME_ZONE))->format($platform->getDateTimeFormatString());
    }

    public static function readTimestamp(mixed $raw): ?DateTimeImmutable
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return new DateTimeImmutable(substr((string) $raw, 0, 19), new DateTimeZone(self::TIME_ZONE));
    }

    /**
     * Normalised string of a database value for the canonical form (null stays null). See docs/SEALING.md.
     */
    public static function normalize(mixed $raw, ?Type $type, AbstractPlatform $platform): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (is_resource($raw)) {
            $raw = (string) stream_get_contents($raw);
        }

        if ($type instanceof JsonType) {
            $decoded = self::decodeJson($raw);

            return $decoded === null ? (string) $raw : CanonicalForm::json($decoded['value']);
        }

        if ($type instanceof BooleanType) {
            $raw = (bool) $type->convertToPHPValue($raw, $platform);
        }

        if (is_bool($raw)) {
            return $raw ? '1' : '0';
        }

        if ($type instanceof Type && self::isTemporal($type)) {
            $value = $type->convertToPHPValue($raw, $platform);

            return $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s.u') : (string) $raw;
        }

        return (string) $raw;
    }

    /** Canonical JSON entry of the top-level keys of a JSON column value (null when it has none). */
    public static function normalizeKeys(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (is_resource($raw)) {
            $raw = (string) stream_get_contents($raw);
        }

        $decoded = self::decodeJson($raw);

        return $decoded === null ? null : CanonicalForm::keys($decoded['value']);
    }

    /** The last sealed row (genesis when the chain is empty) and the highest sealed action log id. */
    public function head(Connection $connection): ChainHead
    {
        $row = $connection->fetchAssociative($connection->getDatabasePlatform()->modifyLimitQuery(
            'SELECT chain_seq, row_hash, action_log_id, sealed_at FROM ' . $this->schema->sealTable() . ' ORDER BY chain_seq DESC',
            1,
        ));

        if ($row === false) {
            return ChainHead::genesis();
        }

        return new ChainHead((int) $row['chain_seq'], (string) $row['row_hash'], (int) $row['action_log_id'], self::readTimestamp($row['sealed_at']));
    }

    public function highestSealedLogId(Connection $connection): ?int
    {
        $max = $connection->fetchOne('SELECT MAX(action_log_id) FROM ' . $this->schema->sealTable());

        return $max === null || $max === false ? null : (int) $max;
    }

    public function latestCheckpoint(Connection $connection): ?AuditCheckpoint
    {
        return $this->checkpoints($connection, 1)[0] ?? null;
    }

    /**
     * @return list<AuditCheckpoint> newest first
     */
    public function checkpoints(Connection $connection, int $limit): array
    {
        $table = $this->schema->sealTable();
        $rows  = $connection->fetchAllAssociative($connection->getDatabasePlatform()->modifyLimitQuery(
            'SELECT e.chain_seq, e.entry_up_to, e.prev_hash, e.entry_reason, e.entry_actor, e.sealed_at,'
            . ' (SELECT COUNT(*) FROM ' . $table . ' p WHERE p.pruned_by = e.chain_seq) AS pruned_count'
            . ' FROM ' . $table . " e WHERE e.kind = 'checkpoint' ORDER BY e.chain_seq DESC",
            max(1, $limit),
        ));

        $checkpoints = [];
        foreach ($rows as $row) {
            $checkpoints[] = new AuditCheckpoint(
                (int) $row['chain_seq'],
                (int) $row['entry_up_to'],
                (string) $row['prev_hash'],
                (int) $row['pruned_count'],
                (string) $row['entry_reason'],
                $row['entry_actor'] === null ? null : (string) $row['entry_actor'],
                self::readTimestamp($row['sealed_at']) ?? $this->now(),
            );
        }

        return $checkpoints;
    }

    /**
     * Entries of each kind up to a chain position.
     *
     * @return array{row: int, checkpoint: int, redaction: int}
     */
    public function kindCounts(Connection $connection, int $upToSeq): array
    {
        $counts = ['row' => 0, 'checkpoint' => 0, 'redaction' => 0];
        foreach ($connection->fetchAllAssociative('SELECT kind, COUNT(*) AS n FROM ' . $this->schema->sealTable() . ' WHERE chain_seq <= ? GROUP BY kind', [$upToSeq], [ParameterType::INTEGER]) as $row) {
            if (isset($counts[$row['kind']])) {
                $counts[$row['kind']] = (int) $row['n'];
            }
        }

        return $counts;
    }

    /**
     * Count and {@see CanonicalForm::setDigest()} of the seal rows whose `$column` (`pruned_by` / `redacted_by`) is
     * `$entrySeq`, streamed in keyset batches.
     *
     * @return array{int, string}
     */
    public function markedSet(Connection $connection, string $column, int $entrySeq): array
    {
        $sql     = $connection->getDatabasePlatform()->modifyLimitQuery('SELECT chain_seq FROM ' . $this->schema->sealTable() . ' WHERE ' . $column . ' = ? AND chain_seq > ? ORDER BY chain_seq ASC', self::DIGEST_BATCH);
        $context = hash_init('sha256');
        $count   = 0;
        $after   = 0;
        do {
            $seqs = $connection->fetchFirstColumn($sql, [$entrySeq, $after], [ParameterType::INTEGER, ParameterType::INTEGER]);
            foreach ($seqs as $seq) {
                hash_update($context, (int) $seq . "\n");
                $after = (int) $seq;
                ++$count;
            }
        } while (count($seqs) === self::DIGEST_BATCH);

        return [$count, hash_final($context)];
    }

    /**
     * Canonical form of the checkpoint / redaction entry at `$chainSeq`, from its stored fields and the rows it names.
     */
    public function entryCanonical(Connection $connection, int $chainSeq, string $kind, string $at, ?string $reason, ?string $actor, ?int $upTo): string
    {
        [$prunedCount, $pruned]     = $this->markedSet($connection, 'pruned_by', $chainSeq);
        [$redactedCount, $redacted] = $this->markedSet($connection, 'redacted_by', $chainSeq);

        return CanonicalForm::entry($chainSeq, $kind, [
            'at'             => $at,
            'reason'         => $reason,
            'actor'          => $actor,
            'up_to'          => $upTo,
            'pruned_count'   => $prunedCount,
            'pruned'         => $pruned,
            'redacted_count' => $redactedCount,
            'redacted'       => $redacted,
        ]);
    }

    /**
     * Appends a checkpoint / redaction entry at `$head->chainSeq + 1`; the rows it names must already be marked with
     * that position. Signed through the key port when one is configured.
     */
    public function appendEntry(Connection $connection, ChainHead $head, string $kind, ?string $reason, ?string $actor, ?int $upTo, ?AuditSealKeyProviderInterface $keys): ChainHead
    {
        $seq  = $head->chainSeq + 1;
        $now  = $this->now();
        $at   = $now->format(self::ENTRY_TIME_FORMAT);
        $hash = CanonicalForm::rowHash($head->hash, $this->entryCanonical($connection, $seq, $kind, $at, $reason, $actor, $upTo));
        $connection->insert($this->schema->sealTable(), [
            'chain_seq'    => $seq,
            'kind'         => $kind,
            'prev_hash'    => $head->hash,
            'row_hash'     => $hash,
            'algo'         => SealAlgorithm::V1,
            'sealed_at'    => self::timestampParameter($now, $connection->getDatabasePlatform()),
            'entry_reason' => $reason,
            'entry_actor'  => $actor,
            'entry_up_to'  => $upTo,
            'signature'    => $keys instanceof AuditSealKeyProviderInterface ? base64_encode($keys->sign($hash)) : null,
            'key_id'       => $keys?->keyId(),
        ]);

        return new ChainHead($seq, $hash, null, $now);
    }

    /**
     * The newest stored anchor created in `[$since, $until]`, or any newest anchor without bounds.
     */
    public function latestAnchor(Connection $connection, ?DateTimeImmutable $since = null, ?DateTimeImmutable $until = null): ?ChainAnchor
    {
        $platform = $connection->getDatabasePlatform();
        $sql      = 'SELECT head_seq, head_hash, row_count, checkpoint_count, redaction_count, algo, created_at, signature, key_id, signature_algorithm FROM ' . $this->schema->anchorTable();
        $params   = [];
        if ($since instanceof DateTimeImmutable && $until instanceof DateTimeImmutable) {
            $sql .= ' WHERE created_at >= ? AND created_at <= ?';
            $params = [self::timestampParameter($since, $platform), self::timestampParameter($until, $platform)];
        }

        $row = $connection->fetchAssociative($platform->modifyLimitQuery($sql . ' ORDER BY id DESC', 1), $params);
        if ($row === false) {
            return null;
        }

        return new ChainAnchor(
            (string) $row['algo'],
            (int) $row['head_seq'],
            (string) $row['head_hash'],
            (int) $row['row_count'],
            self::readTimestamp($row['created_at']) ?? $this->now(),
            $row['signature'] === null ? null : (string) $row['signature'],
            $row['key_id'] === null ? null : (string) $row['key_id'],
            $row['signature_algorithm'] === null ? null : (string) $row['signature_algorithm'],
            (int) $row['checkpoint_count'],
            (int) $row['redaction_count'],
        );
    }

    /**
     * @return array{value: mixed}|null
     */
    private static function decodeJson(mixed $raw): ?array
    {
        if (!is_string($raw)) {
            return ['value' => $raw];
        }

        try {
            return ['value' => json_decode(CanonicalForm::tagNumbers($raw), true, 512, JSON_THROW_ON_ERROR)];
        } catch (JsonException) {
            return null;
        }
    }

    private static function isTemporal(Type $type): bool
    {
        return preg_match('/(Date|Time)[A-Za-z]*Type$/', $type::class) === 1;
    }
}
